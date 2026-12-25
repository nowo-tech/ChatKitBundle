<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\History;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;

use function max;
use function min;

/**
 * 2.45 (D1–D3): the timeline position (`sort_key`, microseconds since the epoch) of a message.
 *
 * - **Native rows** (D2): `max(created_at, conversation.last_sort_key + 1)`, with `last_sort_key` moved in the same
 *   statement. That `UPDATE` of the conversation row takes (or keeps) the conversation's row lock, so it runs in the unit
 *   that inserts the message, before the insert (house rule: the parent row locked before a child row takes its
 *   foreign-key lock on it): natives are strictly increasing in both id and sort key, and an id read cursor stays exact
 *   on them. The time is the message's own `created_at` (the writer's clock), never this class's.
 * - **Imported rows** (D3): `min(source time, now)`, at least 1: never in the future, so a later native never sorts
 *   before them.
 *
 * Stateless (FrankenPHP worker mode): static functions over the caller's manager.
 *
 * @internal
 */
final class ChatSortKeys
{
    /**
     * The microseconds since the epoch of a time (at least 1: 0 marks a row not filled yet).
     */
    public static function of(DateTimeImmutable $at): int
    {
        return max(1, (int) $at->format('U') * 1_000_000 + (int) $at->format('u'));
    }

    /**
     * D3: the key of an imported row: its original time, never after the import time.
     *
     * @param DateTimeImmutable $createdAt The original time
     * @param DateTimeImmutable $now The import time
     */
    public static function imported(DateTimeImmutable $createdAt, DateTimeImmutable $now): int
    {
        return min(self::of($createdAt), self::of($now));
    }

    /**
     * D2: stamps a native message (a no-op for one that has a key already, e.g. an imported row). Call it in the unit
     * that inserts the message, before the flush.
     *
     * @param EntityManagerInterface $entityManager The manager the message is persisted with
     * @param ChatMessage $message The new message
     */
    public static function stamp(EntityManagerInterface $entityManager, ChatMessage $message): void
    {
        if ($message->getSortKey() !== 0) {
            return;
        }
        $message->placeAt(self::next($entityManager, $message->getConversation(), self::of($message->getCreatedAt())));
    }

    /**
     * D2: the next native key of a conversation at a time (and `last_sort_key` moved to it). A conversation not stored
     * yet keeps it in memory (it is inserted with the value).
     *
     * @param EntityManagerInterface $entityManager The manager
     * @param ChatConversation $conversation The conversation
     * @param int $at The writer's time (microseconds)
     */
    public static function next(EntityManagerInterface $entityManager, ChatConversation $conversation, int $at): int
    {
        $id = $conversation->getId();
        // Not stored yet: no id (an identity column), or an id but still waiting for its insert (a sequence, as on
        // PostgreSQL, gives the id at persist time). The value goes in with the row.
        if ($id === null || $entityManager->getUnitOfWork()->isScheduledForInsert($conversation)) {
            return self::inMemory($conversation, $at);
        }
        $metadata   = $entityManager->getClassMetadata(ChatConversation::class);
        $table      = $metadata->getTableName();
        $column     = $metadata->getColumnName('lastSortKey');
        $idColumn   = $metadata->getSingleIdentifierColumnName();
        $connection = $entityManager->getConnection();
        $updated    = $connection->executeStatement(
            'UPDATE ' . $table . ' SET ' . $column . ' = CASE WHEN ' . $column . ' + 1 > ? THEN ' . $column . ' + 1 ELSE ? END WHERE ' . $idColumn . ' = ?',
            [$at, $at, $id],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER],
        );

        if ($updated === 0) {
            // No such row (yet): never key 0.
            return self::inMemory($conversation, $at);
        }

        // The row is ours now (the update holds its lock): the locking read returns the value just written.
        return (int) ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
            ->select($column)->from($table)->where($idColumn . ' = :id')
            ->setParameter('id', $id, ParameterType::INTEGER));
    }

    /**
     * The next key of a conversation that is not stored yet, kept on the entity (its insert writes it).
     */
    private static function inMemory(ChatConversation $conversation, int $at): int
    {
        $key = max($at, $conversation->getLastSortKey() + 1);
        $conversation->placedUpTo($key);

        return $key;
    }

    /**
     * Moves `last_sort_key` up to at least `$key` (history rows moved into a conversation under its lock: a later native
     * then never sorts before them, even with a skewed clock).
     */
    public static function raise(EntityManagerInterface $entityManager, int $conversationId, int $key): void
    {
        $metadata = $entityManager->getClassMetadata(ChatConversation::class);
        $column   = $metadata->getColumnName('lastSortKey');
        $entityManager->getConnection()->executeStatement(
            'UPDATE ' . $metadata->getTableName() . ' SET ' . $column . ' = ? WHERE ' . $metadata->getSingleIdentifierColumnName() . ' = ? AND ' . $column . ' < ?',
            [$key, $conversationId, $key],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }
}
