<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function strlen;
use function substr;

/**
 * 2.51 (spec 028): asks the host's {@see ChatPurgeHoldInterface} and gives a safe answer. Without a host service nothing
 * is held ({@see self::active()}), but what a hold kept before is not deleted whole either ({@see self::traces()}): a
 * service that is missing by mistake counts as one that fails.
 *
 * Fail closed: a question that throws, or whose answer is not a list of strings (integer ids are accepted), keeps
 * everything it was about and logs one warning with ids only. Each question runs in a savepoint, so a failed query of
 * the host never aborts the unit it was asked in (PostgreSQL).
 *
 * But for a deadlock, a lock wait timeout and a lost connection, which end the unit of work: it deletes nothing.
 *
 * Stateless: every question reaches the host, no answer is kept (FrankenPHP worker mode, REQ-RUNTIME-002).
 *
 * @internal
 */
final readonly class ChatPurgeHolds
{
    /** Author keys per question, and per page of a conversation's authors. */
    public const int AUTHORS = 500;

    /** Ids named in a warning at most. */
    private const int LOGGED = 50;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatMessageHeldRepository $kept What is kept already
     * @param ChatUserReferences $refs The user columns of the message table
     * @param ChatPurgeHoldInterface|null $host The host's service; null: nothing is ever held
     * @param LoggerInterface|null $logger Warns about a question that failed (ids only)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatMessageHeldRepository $kept,
        private ChatUserReferences $refs = new ChatUserReferences(),
        private ?ChatPurgeHoldInterface $host = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether the host has a hold service at all.
     */
    public function active(): bool
    {
        return $this->host instanceof ChatPurgeHoldInterface;
    }

    /**
     * Whether anything a hold kept is still stored (three existence reads; the host is not asked).
     */
    public function traces(): bool
    {
        return $this->kept->traces();
    }

    /**
     * Which of these conversations the host keeps.
     *
     * @param list<int> $conversationIds Row ids (their rows locked by the caller)
     *
     * @return list<int>|null The kept ones; null when the question failed (keep them all)
     */
    public function conversations(array $conversationIds): ?array
    {
        $host = $this->host;
        if (!$host instanceof ChatPurgeHoldInterface || $conversationIds === []) {
            return [];
        }
        $described = $this->describe($conversationIds);
        $asked     = [];
        foreach ($described as $conversation) {
            $asked[$conversation['conversation']] = $conversation;
        }
        $held = $this->ask('heldConversations', ['conversations' => array_map(strval(...), array_keys($asked))], static fn (): array => $host->heldConversations(array_values($asked)));
        if ($held === null) {
            return null;
        }

        return array_keys(array_filter($described, static fn (array $conversation): bool => in_array($conversation['conversation'], $held, true)));
    }

    /**
     * Which of these authors the host keeps.
     *
     * @param list<string> $authorKeys User references
     *
     * @return list<string>|null The kept ones; null when a question failed (keep them all)
     */
    public function authors(array $authorKeys): ?array
    {
        $host = $this->host;
        if (!$host instanceof ChatPurgeHoldInterface) {
            return [];
        }
        $kept = [];
        foreach (array_chunk(array_values(array_unique(array_filter($authorKeys, static fn (string $key): bool => $key !== ''))), self::AUTHORS) as $keys) {
            $held = $this->ask('heldAuthors', ['authors' => $keys], static fn (): array => $host->heldAuthors($keys));
            if ($held === null) {
                return null;
            }
            $kept = [...$kept, ...array_values(array_filter($keys, static fn (string $key): bool => in_array($key, $held, true)))];
        }

        return $kept;
    }

    /**
     * Whether the text and the files of a message of this author, deleted or edited by a person, stay stored.
     *
     * @param int $conversationId Row id of the conversation
     * @param string $authorKey The author's user reference; '' for none
     *
     * @return bool|null Null when the question failed (keep)
     */
    public function keepsDeleted(int $conversationId, string $authorKey): ?bool
    {
        $host = $this->host;
        if (!$host instanceof ChatPurgeHoldInterface) {
            return false;
        }
        $uuid = $this->describe([$conversationId])[$conversationId]['conversation'] ?? '';
        $held = $this->ask('keepsDeletedBody', ['conversations' => [$uuid], 'authors' => [$authorKey]], static fn (): array => $host->keepsDeletedBody($uuid, $authorKey) ? [$uuid] : []);

        return $held === null ? null : $held !== [];
    }

    /**
     * The user references of everybody who wrote in the conversation, read in pages of distinct authors (never its
     * messages). Read before the unit of work that deletes, so the unit's first statement stays its lock.
     *
     * @return list<string>
     */
    public function authorsOf(int $conversationId): array
    {
        if (!$this->active()) {
            return [];
        }
        $author  = $this->refs->identity('m', 'author');
        $authors = [];
        $places  = $this->wholeOf($conversationId);
        do {
            $qb = $this->entityManager->createQueryBuilder()->select('DISTINCT ' . $author . ' AS author')->from(ChatMessage::class, 'm')
                ->where('IDENTITY(m.conversation) IN (:c) AND ' . $author . ' IS NOT NULL')->setParameter('c', $places)
                ->orderBy('author', 'ASC')->setMaxResults(self::AUTHORS);
            if ($authors !== []) {
                $qb->andWhere($author . ' > :after')->setParameter('after', $this->refs->sqlValue($authors[array_key_last($authors)]));
            }
            $page    = array_values(array_map(strval(...), $qb->getQuery()->getSingleColumnResult()));
            $authors = [...$authors, ...$page];
        } while (count($page) === self::AUTHORS);

        return $authors;
    }

    /**
     * How the host knows these conversations: their own uuid, or for a history snapshot and a hidden conversation the
     * one of the conversation they belong to.
     *
     * @param list<int> $conversationIds
     *
     * @return array<int, string> row id => conversation uuid
     */
    public function uuidsOf(array $conversationIds): array
    {
        return $conversationIds === [] ? [] : array_map(static fn (array $conversation): string => $conversation['conversation'], $this->describe($conversationIds));
    }

    /**
     * What goes, or must stay, with a conversation that is deleted whole: itself, its hidden conversation, and the
     * history snapshots of its channel (without the channel the host could not recognise them, and their files would
     * lose the conversation they are stored for).
     *
     * @return list<int>
     */
    private function wholeOf(int $conversationId): array
    {
        $connection = $this->entityManager->getConnection();
        $channels   = $this->entityManager->getClassMetadata(ChatChannel::class);
        $of         = $channels->getSingleAssociationJoinColumnName('conversation');
        $uuid       = $connection->fetchOne('SELECT uuid FROM ' . $this->conversationTable() . ' WHERE id = ?', [$conversationId], [ParameterType::INTEGER]);
        $hidden     = array_keys(array_filter($connection->fetchAllKeyValue('SELECT id, channel_key FROM ' . $this->conversationTable() . ' WHERE channel_key = ?', [ChatChannelKey::SHELF . $uuid]), static fn (mixed $key): bool => ChatChannelKey::isShelf((string) $key)));
        $snapshots  = $connection->fetchFirstColumn(
            'SELECT s.' . $of . ' FROM ' . $channels->getTableName() . ' s INNER JOIN ' . $channels->getTableName() . ' t ON t.id = s.' . $channels->getColumnName('shadowOfId') . ' WHERE t.' . $of . ' = ?',
            [$conversationId],
            [ParameterType::INTEGER],
        );

        return array_values(array_unique(array_map(intval(...), [$conversationId, ...$hidden, ...$snapshots])));
    }

    private function conversationTable(): string
    {
        return $this->entityManager->getClassMetadata(ChatConversation::class)->getTableName();
    }

    /**
     * Whether a conversation that would be deleted whole (channel trash, deleteConversation(), purgeChannel()) stays: the
     * host keeps it, or keeps one of its authors, or something kept of its deleted and edited messages. Without a host
     * service it stays while anything a hold kept of it is stored.
     *
     * @param int $conversationId Row id (its row locked by the caller)
     * @param list<string> $authorKeys {@see self::authorsOf()}
     */
    public function keepsWhole(int $conversationId, array $authorKeys): bool
    {
        if (!$this->active()) {
            if (!$this->traces() || !$this->kept->tracesIn($this->wholeOf($conversationId))) {
                return false;
            }
            $this->logger?->error('ChatKit: no hold service is configured, but a hold kept something of this conversation; it is not deleted.', ['conversations' => array_values($this->uuidsOf([$conversationId]))]);

            return true;
        }
        if ($this->conversations([$conversationId]) !== []) {
            return true;
        }
        $kept = $this->kept->authorsIn($this->wholeOf($conversationId));
        if ($this->authors([...$authorKeys, ...$kept]) !== []) {
            return true;
        }
        foreach ($kept as $authorKey) {
            if ($this->keepsDeleted($conversationId, $authorKey) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * How the host knows each conversation: a shadow channel (an import's staging area or a history snapshot) by the
     * channel it belongs to.
     *
     * @param list<int> $conversationIds
     *
     * @return array<int, array{conversation: string, scope: string, channel: string|null}>
     */
    private function describe(array $conversationIds): array
    {
        $conversations = $this->conversationTable();
        $metadata      = $this->entityManager->getClassMetadata(ChatChannel::class);
        $channels      = $metadata->getTableName();
        $of            = $metadata->getSingleAssociationJoinColumnName('conversation');
        $shadow        = $metadata->getColumnName('shadowOfId');
        $scope         = $metadata->getColumnName('scopeKey');
        $read          = fn (string $column, array $values): array => $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT c.id, c.uuid, c.channel_key AS place, ch.uuid AS channel, ch.' . $scope . ' AS scope, tc.uuid AS main_uuid, t.uuid AS main_channel FROM ' . $conversations . ' c'
            . ' LEFT JOIN ' . $channels . ' ch ON ch.' . $of . ' = c.id'
            . ' LEFT JOIN ' . $channels . ' t ON t.id = ch.' . $shadow
            . ' LEFT JOIN ' . $conversations . ' tc ON tc.id = t.' . $of
            . ' WHERE c.' . $column . ' IN (?) ORDER BY c.id',
            [$values],
            [$column === 'id' ? ArrayParameterType::INTEGER : ArrayParameterType::STRING],
        );
        $view = static function (array $row): array {
            $channel = $row['main_channel'] ?? $row['channel'];

            return [
                'conversation' => (string) ($row['main_uuid'] ?? $row['uuid']),
                'scope'        => (string) $row['scope'],
                'channel'      => $channel === null ? null : (string) $channel,
            ];
        };
        $described = [];
        $hidden    = [];
        foreach ($read('id', array_values(array_unique($conversationIds))) as $row) {
            $id             = (int) $row['id'];
            $described[$id] = $view($row);
            if (ChatChannelKey::isShelf((string) $row['place'])) {
                // A hidden conversation: described as the one it belongs to, below.
                $hidden[$id]    = substr((string) $row['place'], strlen(ChatChannelKey::SHELF));
                $described[$id] = ['conversation' => $hidden[$id], 'scope' => '', 'channel' => null];
            }
        }
        if ($hidden !== []) {
            $mains = [];
            foreach ($read('uuid', array_values(array_unique($hidden))) as $row) {
                $mains[(string) $row['uuid']] = $view($row);
            }
            foreach ($hidden as $id => $uuid) {
                $described[$id] = $mains[$uuid] ?? $described[$id];
            }
        }

        return $described;
    }

    /**
     * One question to the host: its answer as strings, or null when it failed.
     *
     * @param string $question The method asked
     * @param array<string, list<string>> $ids What it was about
     * @param Closure(): array<mixed> $ask
     *
     * @return list<string>|null
     */
    private function ask(string $question, array $ids, Closure $ask): ?array
    {
        try {
            $answer = [];
            foreach (ChatKitSavepoint::write($this->entityManager, $ask) as $value) {
                if (!is_string($value) && !is_int($value)) {
                    throw new UnexpectedValueException('The answer is not a list of strings.');
                }
                $answer[] = (string) $value;
            }

            return $answer;
        } catch (Throwable $failure) {
            for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RetryableException || $cause instanceof ConnectionException) {
                    // A deadlock, a lock wait that timed out or a lost connection: the server may have rolled the unit
                    // back and dropped its locks, so nothing more is written in it.
                    throw $failure;
                }
            }
            $this->logger?->warning('ChatKit: the hold service failed; everything asked about is kept.', [
                'question'  => $question,
                'exception' => $failure::class,
            ] + array_map(static fn (array $list): array => array_slice($list, 0, self::LOGGED), $ids));

            return null;
        }
    }
}
