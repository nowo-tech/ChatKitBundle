<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;

use function array_chunk;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function sort;

use const ARRAY_FILTER_USE_BOTH;
use const ARRAY_FILTER_USE_KEY;

/**
 * 2.51 (spec 028): what `nowo:chat:purge` runs when the host has a hold service ({@see ChatPurgeHolds::active()});
 * without one the command keeps its 2.50 statements.
 *
 * Every step walks its expired rows with a cursor over a total order, a page per unit of work, so a kept row is passed
 * over once per run: it never uses up a batch and never hides the rows behind it. Each unit locks the page's
 * conversations first (by id), reads its rows again under the locks, asks the host once, and deletes what is not kept.
 * A hold committed before the unit starts is honoured; one committed while it runs applies from the next unit on (a host
 * that reads on the same connection sees the unit's snapshot under REPEATABLE READ).
 *
 * Stateless.
 *
 * @internal {@see ChatPurgeCommand}
 */
final readonly class ChatHoldAwarePurge
{
    /** Rows per unit of work. */
    public const int PAGE = 500;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatPurgeHolds $holds Asks the host
     * @param ChatConversationRepository $conversations Locks the conversation rows
     * @param ChatMessageRepository $messages Deletes the messages
     * @param ChatMessageHeldRepository $kept The kept texts
     * @param ChatUserReferences $refs The user columns of the message table
     * @param ChatAttachmentCleanup|null $attachments The files; null: attachments off
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatPurgeHolds $holds,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatMessageHeldRepository $kept,
        private ChatUserReferences $refs = new ChatUserReferences(),
        private ?ChatAttachmentCleanup $attachments = null,
    ) {
    }

    /**
     * Whether the host has a hold service.
     */
    public function active(): bool
    {
        return $this->holds->active();
    }

    /**
     * Clears the kept texts and files whose hold ended.
     *
     * @param int $maxBatches The most units of work that clear something
     *
     * @return array{released: int, kept: int} Messages cleared, and messages still kept
     */
    public function release(DateTimeImmutable $now, int $maxBatches): array
    {
        $released = 0;
        $kept     = 0;
        $after    = 0;
        for ($batches = 0; $batches < $maxBatches;) {
            $page = $this->kept->messagesAfter($after, self::PAGE);
            if ($page === []) {
                break;
            }
            $after  = $page[array_key_last($page)];
            $places = $this->conversationsOf($page);
            $done   = $this->write(fn (): int => $this->releaseUnit($page, $places, $now));
            if ($done > 0) {
                ++$batches;
                $this->attachments?->afterCommit();
            }
            $released += $done;
            $kept += count($page) - $done;
        }

        return ['released' => $released, 'kept' => $kept];
    }

    /**
     * The retention purge: messages older than the cutoff, but for those of a held conversation or author, those with
     * something kept, and the root of a thread with a kept reply.
     *
     * @param int $max The most messages deleted (a unit may go over it by its threads)
     *
     * @return array{deleted: int, kept: int}
     */
    public function messages(DateTimeImmutable $cutoff, DateTimeImmutable $now, int $max): array
    {
        $deleted = 0;
        $kept    = 0;
        $after   = null;
        while ($deleted < $max) {
            $page = $this->expired($cutoff, $after);
            if ($page === []) {
                break;
            }
            $after  = $page[array_key_last($page)];
            $ids    = array_map(static fn (array $row): int => $row['id'], $page);
            $places = array_values(array_unique([...array_map(static fn (array $row): int => $row['conversation'], $page), ...$this->conversationsOf($ids, true)]));
            $unit   = $this->write(fn (): array => $this->messagesUnit($ids, $places, $now));
            if ($unit['files']) {
                $this->attachments?->afterCommit();
            }
            $deleted += $unit['deleted'];
            $kept += $unit['kept'];
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * Pinned links not changed since the cutoff, but for those of a held conversation.
     *
     * @return array{deleted: int, kept: int}
     */
    public function links(DateTimeImmutable $cutoff, int $max): array
    {
        return $this->rows(ChatConversationLink::class, 'IDENTITY(x.conversation)', '((x.updatedAt IS NULL AND x.createdAt < :cutoff) OR x.updatedAt < :cutoff)', $cutoff, $max);
    }

    /**
     * Read times older than the cutoff, but for those of a held conversation (who read a kept message, and when).
     *
     * @return array{deleted: int, kept: int}
     */
    public function readMarks(DateTimeImmutable $cutoff, int $max): array
    {
        return $this->rows(ChatReadMark::class, 'IDENTITY(p.conversation)', 'x.readAt < :cutoff', $cutoff, $max, 'x.participant');
    }

    /**
     * @param list<int> $page Message ids with something kept
     * @param list<int> $places Their conversations, as read before the unit (its first statement is the lock)
     *
     * @return int The messages cleared
     */
    private function releaseUnit(array $page, array $places, DateTimeImmutable $now): int
    {
        $this->conversations->lockIds($places);
        $known   = $this->kept->authorsOf($page);
        $answers = [];
        $ended   = [];
        $deleted = [];
        foreach ($this->read($page) as $id => $message) {
            $author = $message['author'] !== '' ? $message['author'] : $known[$id] ?? '';
            $answer = $answers[$message['conversation'] . ':' . $author] ??= $this->holds->keepsDeleted($message['conversation'], $author) ?? 'failed';
            if ($answer === 'failed') {
                // One failed question keeps the whole page (and is asked once).
                return 0;
            }
            if ($answer) {
                continue;
            }
            $ended[] = $id;
            if ($message['deleted']) {
                $deleted[] = $id;
            }
        }
        $this->kept->deleteFor($ended);
        // Every file of a deleted message goes (a blocked one too, as without a hold); of any other, only the kept ones.
        $this->attachments?->forMessages($deleted, $now);
        $this->attachments?->releaseHeld($ended, $now);

        return count($ended);
    }

    /**
     * @param list<int> $candidates Expired message ids
     * @param list<int> $places The conversations of the candidates and of their replies, as read before the unit
     *
     * @return array{deleted: int, kept: int, files: bool}
     */
    private function messagesUnit(array $candidates, array $places, DateTimeImmutable $now): array
    {
        $locked  = $this->conversations->lockIds($places);
        $expired = $this->read($candidates);
        $replies = $this->read($candidates, true);
        $all     = $expired + $replies;
        if ($all === []) {
            return ['deleted' => 0, 'kept' => 0, 'files' => false];
        }
        $held    = $this->holds->conversations(array_values(array_unique(array_map(static fn (array $row): int => $row['conversation'], $all))));
        $authors = $held === null ? null : $this->holds->authors(array_values(array_unique(array_map(static fn (array $row): string => $row['author'], $all))));
        if ($held === null || $authors === null) {
            // Fail closed: the whole batch stays.
            return ['deleted' => 0, 'kept' => count($expired), 'files' => false];
        }
        $texts = array_flip($this->kept->among(array_keys($all)));
        $keep  = array_filter($all, static fn (array $row, int $id): bool => in_array($row['conversation'], $held, true)
            || in_array($row['author'], $authors, true) || isset($texts[$id])
            // Moved to another conversation since the page was read (its lock is not held): the next run asks.
            || !in_array($row['conversation'], $locked, true), ARRAY_FILTER_USE_BOTH);
        foreach ($keep as $row) {
            // A root stays with its text while one of its replies stays.
            if ($row['root'] !== null && isset($expired[$row['root']])) {
                $keep[$row['root']] = $expired[$row['root']];
            }
        }
        $gone = array_diff(array_keys($expired), array_keys($keep));
        $gone = [...$gone, ...array_keys(array_filter($replies, static fn (array $row): bool => $row['root'] !== null && in_array($row['root'], $gone, true)))];
        // Replies first (they point at their roots).
        $gone    = array_values(array_unique($gone));
        $ordered = [...array_filter($gone, static fn (int $id): bool => $all[$id]['root'] !== null), ...array_filter($gone, static fn (int $id): bool => $all[$id]['root'] === null)];
        $files   = false;
        $deleted = 0;
        foreach (array_chunk($ordered, self::PAGE) as $chunk) {
            $files = $this->attachments?->forMessages($chunk, $now) === true || $files;
            $deleted += $this->messages->deleteRows($chunk);
        }
        // A kept root that lost replies counts the ones it still has.
        $roots = array_filter(array_map(static fn (int $id): ?int => $all[$id]['root'], $gone), static fn (?int $root): bool => $root !== null && !in_array($root, $gone, true));
        $this->messages->recountReplies(array_values(array_unique($roots)));

        return ['deleted' => $deleted, 'kept' => count(array_filter($keep, static fn (int $id): bool => isset($expired[$id]), ARRAY_FILTER_USE_KEY)), 'files' => $files];
    }

    /**
     * The next page of expired messages, in `(created_at, id)` order. The cursor carries the column's own text, so a
     * column with fractions of a second never repeats a page.
     *
     * @param array{id: int, conversation: int, at: string}|null $after The last row of the previous page
     *
     * @return list<array{id: int, conversation: int, at: string}>
     */
    private function expired(DateTimeImmutable $cutoff, ?array $after): array
    {
        $metadata   = $this->entityManager->getClassMetadata(ChatMessage::class);
        $connection = $this->entityManager->getConnection();
        $at         = 'm.' . $metadata->getColumnName('createdAt');
        $qb         = $connection->createQueryBuilder()
            ->select('m.id', 'm.' . $metadata->getSingleAssociationJoinColumnName('conversation') . ' AS conversation', $at . ' AS at')
            ->from($metadata->getTableName(), 'm')
            ->where($at . ' < :cutoff')->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->orderBy($at, 'ASC')->addOrderBy('m.id', 'ASC')->setMaxResults(self::PAGE);
        if ($after !== null) {
            $qb->andWhere($at . ' >= :at AND (' . $at . ' > :at OR m.id > :id)')->setParameter('at', $after['at'])->setParameter('id', $after['id'], ParameterType::INTEGER);
        }

        return array_values(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'conversation' => (int) $row['conversation'], 'at' => (string) $row['at']], $qb->executeQuery()->fetchAllAssociative()));
    }

    /**
     * These messages, or the replies of their threads, as they are now.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{conversation: int, root: int|null, author: string, deleted: bool}>
     */
    private function read(array $ids, bool $replies = false): array
    {
        $rows = [];
        foreach ($this->entityManager->createQueryBuilder()
            ->select('m.id', 'IDENTITY(m.conversation) AS conversation', 'IDENTITY(m.threadRoot) AS root', $this->refs->identity('m', 'author') . ' AS author', 'm.deletedAt AS gone')
            ->from(ChatMessage::class, 'm')->where(($replies ? 'IDENTITY(m.threadRoot)' : 'm.id') . ' IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('m.id', 'ASC')->getQuery()->getArrayResult() as $row) {
            $rows[(int) $row['id']] = [
                'conversation' => (int) $row['conversation'],
                'root'         => $row['root'] === null ? null : (int) $row['root'],
                'author'       => (string) $row['author'],
                'deleted'      => $row['gone'] !== null,
            ];
        }

        return $rows;
    }

    /**
     * The conversations of these messages, or of the replies of their threads.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function conversationsOf(array $ids, bool $replies = false): array
    {
        return array_values(array_map(intval(...), $this->entityManager->createQueryBuilder()->select('DISTINCT IDENTITY(m.conversation)')
            ->from(ChatMessage::class, 'm')->where(($replies ? 'IDENTITY(m.threadRoot)' : 'm.id') . ' IN (:ids)')->setParameter('ids', $ids)->getQuery()->getSingleColumnResult()));
    }

    /**
     * Walks the expired rows of a table that hang on a conversation, by id, and deletes those not of a held one.
     *
     * @param class-string $class
     * @param string $conversation The DQL path of the conversation id
     * @param string $expired The DQL condition (`:cutoff`)
     * @param string|null $through The relation the path goes through, joined as `p`
     *
     * @return array{deleted: int, kept: int}
     */
    private function rows(string $class, string $conversation, string $expired, DateTimeImmutable $cutoff, int $max, ?string $through = null): array
    {
        $deleted = 0;
        $kept    = 0;
        $after   = 0;
        while ($deleted < $max) {
            $qb = $this->entityManager->createQueryBuilder()->select('x.id', $conversation . ' AS conversation')->from($class, 'x')
                ->where($expired . ' AND x.id > :after')->setParameter('cutoff', $cutoff)->setParameter('after', $after)
                ->orderBy('x.id', 'ASC')->setMaxResults(self::PAGE);
            if ($through !== null) {
                $qb->innerJoin($through, 'p');
            }
            /** @var array<int, int> $page row id => conversation id */
            $page = [];
            foreach ($qb->getQuery()->getArrayResult() as $row) {
                $page[(int) $row['id']] = (int) $row['conversation'];
            }
            if ($page === []) {
                break;
            }
            $after = array_key_last($page);
            $gone  = $this->write(function () use ($class, $page, $expired, $cutoff): int {
                $places = array_values(array_unique($page));
                sort($places);
                $this->conversations->lockIds($places);
                $held = $this->holds->conversations($places);
                $ids  = $held === null ? [] : array_keys(array_filter($page, static fn (int $place): bool => !in_array($place, $held, true)));

                // The condition again: a link changed since the page was read is not expired any more.
                return $ids === [] ? 0 : (int) $this->entityManager->createQueryBuilder()->delete($class, 'x')->where('x.id IN (:ids) AND ' . $expired)
                    ->setParameter('ids', $ids)->setParameter('cutoff', $cutoff)->getQuery()->execute();
            });
            $deleted += $gone;
            $kept += count($page) - $gone;
        }
        ChatKitManagedRows::forgetGone($this->entityManager, [$class]);

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * @template T
     *
     * @param Closure(): T $unit
     *
     * @return T
     */
    private function write(Closure $unit): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $unit);
    }
}
