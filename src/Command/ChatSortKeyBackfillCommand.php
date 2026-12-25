<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Command;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\History\ChatSortKeys;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\TransientFailureClassifier;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function array_chunk;
use function array_fill;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function intval;
use function is_string;
use function max;
use function min;
use function sprintf;

/**
 * 2.45 (section 10): fills `nowo_chat_message.sort_key` of the messages written before 2.45 (`sort_key = 0`), keeping
 * every conversation's order exactly as it was (the id order).
 *
 * Each conversation is walked from its newest unfilled message down, a batch per unit of work: the unit locks the
 * conversation row first (by primary key; the order of every writer of the conversation), then gives each row
 * `max(1, min(its created_at, the key of the row above it))`. The keys never grow downwards, so the rows keep their id
 * order (equal keys are ordered by id), and the rows not filled yet (0) still sort first, below every filled one: the
 * order is right between two batches too, and while the chat is in use. The highest key moves `last_sort_key` up, so
 * a later native message sorts after them. No message row is locked before it is written (a single `UPDATE … WHERE
 * sort_key = 0`), and nothing is inserted.
 *
 * Safe to run again and while the chat is in use (only `sort_key = 0` rows are written). A lock wait, deadlock or lock
 * timeout stops it with `CONFLICT_001` and exit code 75 (the batches before it are kept: REQ-RUNTIME-003 rule 6). When
 * no unfilled row is left, `merge` and `replace` imports are allowed (the `sort_key_ready` gate, checked per channel).
 */
#[AsCommand(name: 'nowo:chat:sort-key-backfill', description: 'Fill the timeline position of chat messages written before 2.45')]
final class ChatSortKeyBackfillCommand extends Command
{
    /** Largest `--batch`. */
    public const int MAX_BATCH = 5000;

    /** Exit code of a lock conflict (EX_TEMPFAIL: try again later). */
    public const int CONFLICT = ChatSearchIndexCommand::CONFLICT;

    /** Rows per `UPDATE … CASE` statement. */
    private const int STATEMENT_ROWS = 500;

    /** Conversations read per page. */
    private const int CONVERSATIONS_PAGE = 200;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's manager (its connection and mappings only)
     * @param ClockInterface $clock The clock (the ceiling of a conversation without any filled row)
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock = new Clock(),
    ) {
        parent::__construct();
    }

    /**
     * Whether a conversation has no unfilled row (the `sort_key_ready` gate of `merge` / `replace`).
     *
     * @param EntityManagerInterface $entityManager ChatKit's manager
     * @param int $conversationId The conversation
     */
    public static function isFilled(EntityManagerInterface $entityManager, int $conversationId): bool
    {
        $metadata = $entityManager->getClassMetadata(ChatMessage::class);

        return $entityManager->getConnection()->createQueryBuilder()
            ->select('1')->from($metadata->getTableName())
            ->where($metadata->getSingleAssociationJoinColumnName('conversation') . ' = :c AND ' . $metadata->getColumnName('sortKey') . ' = 0')
            ->setParameter('c', $conversationId, ParameterType::INTEGER)
            ->setMaxResults(1)
            ->executeQuery()->fetchOne() === false;
    }

    protected function configure(): void
    {
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Messages per unit of work (at most 5000)', '5000')
            ->addOption('after-conversation', null, InputOption::VALUE_REQUIRED, 'Start after this conversation id (resume)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io           = new SymfonyStyle($input, $output);
        $batch        = min(self::MAX_BATCH, max(1, (int) $input->getOption('batch')));
        $after        = max(0, (int) $input->getOption('after-conversation'));
        $connection   = $this->entityManager->getConnection();
        $conversation = $this->entityManager->getClassMetadata(ChatConversation::class);
        $filled       = 0;
        $done         = 0;
        do {
            $ids = array_map(intval(...), $connection->fetchFirstColumn(
                sprintf('SELECT %1$s FROM %2$s WHERE %1$s > ? ORDER BY %1$s LIMIT %3$d', $conversation->getSingleIdentifierColumnName(), $conversation->getTableName(), self::CONVERSATIONS_PAGE),
                [$after],
                [ParameterType::INTEGER],
            ));
            foreach ($ids as $id) {
                try {
                    while (($written = $this->unit($connection, $id, $batch)) > 0) {
                        $filled += $written;
                    }
                } catch (Throwable $exception) {
                    if (!(new TransientFailureClassifier())->isTransient($exception)) {
                        throw $exception;
                    }
                    $io->error(sprintf('%s: a lock wait, deadlock or lock timeout stopped the batch of conversation %d; it was rolled back, the batches before it are kept (%d message(s) filled). Run again with --after-conversation=%d.', ConflictCode::RETRY_SAFE, $id, $filled, $after));

                    return self::CONFLICT;
                }
                $after = $id;
                ++$done;
            }
        } while (count($ids) === self::CONVERSATIONS_PAGE);

        $io->success(sprintf('Filled the timeline position of %d chat message(s) in %d conversation(s); merge and replace imports are allowed.', $filled, $done));

        return Command::SUCCESS;
    }

    /**
     * One unit of work: the next batch of unfilled rows of a conversation, newest first.
     *
     * @return int The rows written (0: the conversation is done)
     */
    private function unit(Connection $connection, int $conversationId, int $batch): int
    {
        $metadata     = $this->entityManager->getClassMetadata(ChatMessage::class);
        $conversation = $this->entityManager->getClassMetadata(ChatConversation::class);
        $table        = $metadata->getTableName();
        $id           = $metadata->getSingleIdentifierColumnName();
        $key          = $metadata->getColumnName('sortKey');
        $created      = $metadata->getColumnName('createdAt');
        $owner        = $metadata->getSingleAssociationJoinColumnName('conversation');
        $now          = ChatSortKeys::of($this->clock->now());
        $em           = $this->entityManager;

        // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
        return (int) ChatKitTransactionRunner::forConnection($connection, null)->run(static function () use ($connection, $conversationId, $batch, $table, $id, $key, $created, $owner, $now, $conversation, $em): int {
            // The parent row first (as every writer of the conversation), then everything read again under it.
            if (ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()->select($conversation->getSingleIdentifierColumnName())
                ->from($conversation->getTableName())->where($conversation->getSingleIdentifierColumnName() . ' = :id')
                ->setParameter('id', $conversationId, ParameterType::INTEGER)) === false) {
                return 0;
            }
            $rows = $connection->fetchAllAssociative(
                sprintf('SELECT %1$s AS id, %2$s AS created FROM %3$s WHERE %4$s = ? AND %5$s = 0 ORDER BY %1$s DESC LIMIT %6$d', $id, $created, $table, $owner, $key, $batch),
                [$conversationId],
                [ParameterType::INTEGER],
            );
            if ($rows === []) {
                return 0;
            }
            // Every filled row (a later native, an imported row, the batch above) sorts after the rows filled now.
            $lowest  = $connection->fetchOne(sprintf('SELECT MIN(%1$s) FROM %2$s WHERE %3$s = ? AND %1$s > 0', $key, $table, $owner), [$conversationId], [ParameterType::INTEGER]);
            $ceiling = $lowest === null || $lowest === false ? $now : (int) $lowest;
            $type    = Type::getType(Types::DATETIME_IMMUTABLE);
            $keys    = [];
            foreach ($rows as $row) {
                $at                     = $type->convertToPHPValue(is_string($row['created']) ? $row['created'] : null, $connection->getDatabasePlatform());
                $ceiling                = max(1, min($at instanceof DateTimeImmutable ? ChatSortKeys::of($at) : $ceiling, $ceiling));
                $keys[(int) $row['id']] = $ceiling;
            }
            $written = 0;
            foreach (array_chunk($keys, self::STATEMENT_ROWS, true) as $chunk) {
                $cases  = [];
                $params = [];
                foreach ($chunk as $row => $value) {
                    $cases[]  = 'WHEN ? THEN ?';
                    $params[] = $row;
                    $params[] = $value;
                }
                $params[] = array_keys($chunk);
                $types    = [...array_fill(0, count($chunk) * 2, ParameterType::INTEGER), ArrayParameterType::INTEGER];
                $written += (int) $connection->executeStatement(
                    sprintf('UPDATE %1$s SET %2$s = CASE %3$s %4$s ELSE %2$s END WHERE %3$s IN (?) AND %2$s = 0', $table, $key, $id, implode(' ', $cases)),
                    $params,
                    $types,
                );
            }
            ChatSortKeys::raise($em, $conversationId, max($keys));

            return $written;
        });
    }
}
