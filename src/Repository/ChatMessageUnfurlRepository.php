<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;

use function array_map;
use function array_values;
use function hash;

/**
 * 2.12 (spec 008): the cached link cards of messages, read and written through ChatKit's private connection (DBAL, one
 * statement each; a unique key another worker took first is not an error).
 *
 * @extends ServiceEntityRepository<ChatMessageUnfurl>
 *
 * @phpstan-type UnfurlRow array{message_id: int, url: string, state: string, title: string|null, description: string|null, site_name: string|null, image_url: string|null, image_width: int|null, image_height: int|null}
 */
class ChatMessageUnfurlRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine manager registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatMessageUnfurl::class);
    }

    /** The unique key of a link. */
    public static function hashOf(string $url): string
    {
        return hash('sha256', $url);
    }

    /**
     * The cached rows of these messages (every state), in one query.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, list<UnfurlRow>> message id => rows in id order
     */
    public function forMessages(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT u.message_id, u.url, u.state, u.title, u.description, u.site_name, u.image_url, u.image_width, u.image_height FROM ' . $this->table() . ' u WHERE u.message_id IN (?) ORDER BY u.message_id, u.id',
            [array_values($messageIds)],
            [ArrayParameterType::INTEGER],
        );
        $byMessage = [];
        foreach ($rows as $row) {
            $byMessage[(int) $row['message_id']][] = [
                'message_id'   => (int) $row['message_id'],
                'url'          => (string) $row['url'],
                'state'        => (string) $row['state'],
                'title'        => $row['title'] === null ? null : (string) $row['title'],
                'description'  => $row['description'] === null ? null : (string) $row['description'],
                'site_name'    => $row['site_name'] === null ? null : (string) $row['site_name'],
                'image_url'    => $row['image_url'] === null ? null : (string) $row['image_url'],
                'image_width'  => $row['image_width'] === null ? null : (int) $row['image_width'],
                'image_height' => $row['image_height'] === null ? null : (int) $row['image_height'],
            ];
        }

        return $byMessage;
    }

    /**
     * Writes one row; false when the link already has one (another worker, or a removal, wrote first).
     *
     * @param array{title?: string|null, description?: string|null, site_name?: string|null, image_url?: string|null, image_width?: int|null, image_height?: int|null} $card
     */
    public function insert(int $messageId, string $url, string $state, array $card, DateTimeImmutable $now): bool
    {
        // 2.51: an id from a sequence is asked first (PostgreSQL with `SEQUENCE` ids: the column has no default).
        $metadata = $this->getClassMetadata();
        $id       = $metadata->idGenerator->isPostInsertGenerator() ? [] : [$metadata->getSingleIdentifierColumnName() => (int) $metadata->idGenerator->generateId($this->getEntityManager(), null)];
        try {
            // A savepoint inside an open transaction: a key another worker took first never aborts the caller's unit.
            ChatKitSavepoint::write($this->getEntityManager(), fn (): int|string => $this->getEntityManager()->getConnection()->insert($this->table(), $id + [
                'message_id'   => $messageId,
                'url'          => $url,
                'url_hash'     => self::hashOf($url),
                'state'        => $state,
                'title'        => $card['title'] ?? null,
                'description'  => $card['description'] ?? null,
                'site_name'    => $card['site_name'] ?? null,
                'image_url'    => $card['image_url'] ?? null,
                'image_width'  => $card['image_width'] ?? null,
                'image_height' => $card['image_height'] ?? null,
                'fetched_at'   => $now,
            ], [
                'message_id'   => ParameterType::INTEGER,
                'image_width'  => ParameterType::INTEGER,
                'image_height' => ParameterType::INTEGER,
                'fetched_at'   => 'datetime_immutable',
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Turns every card of the message into `removed` (content dropped).
     *
     * @return int Rows changed
     */
    public function markRemoved(int $messageId): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE ' . $this->table() . ' SET state = ?, title = NULL, description = NULL, site_name = NULL, image_url = NULL, image_width = NULL, image_height = NULL WHERE message_id = ? AND state <> ?',
            [ChatMessageUnfurl::REMOVED, $messageId, ChatMessageUnfurl::REMOVED],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Drops the cards of these messages (a deleted message). A savepoint inside an open transaction: a failure never
     * aborts the caller's unit (PostgreSQL), it is thrown to the caller.
     *
     * @param list<int> $messageIds
     *
     * @return int Rows removed
     */
    public function removeForMessages(array $messageIds): int
    {
        if ($messageIds === []) {
            return 0;
        }

        return (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): int|string => $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ' . $this->table() . ' WHERE message_id IN (?)', [array_values($messageIds)], [ArrayParameterType::INTEGER]));
    }

    /**
     * 2.12 (audit ZEU-M1): drops the rows of the message's links that its text no longer holds (any state but
     * `removed`, which marks a *Remove preview*).
     *
     * @param list<string> $keep The message's current links
     *
     * @return int Rows removed
     */
    public function removeStale(int $messageId, array $keep): int
    {
        $sql    = 'DELETE FROM ' . $this->table() . ' WHERE message_id = ? AND state <> ?';
        $params = [$messageId, ChatMessageUnfurl::REMOVED];
        $types  = [ParameterType::INTEGER, ParameterType::STRING];
        if ($keep !== []) {
            $sql .= ' AND url_hash NOT IN (?)';
            $params[] = array_values(array_map(self::hashOf(...), $keep));
            $types[]  = ArrayParameterType::STRING;
        }

        return (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): int|string => $this->getEntityManager()->getConnection()->executeStatement($sql, $params, $types));
    }

    /**
     * 2.12 (audit ZEU-L1): whether the message still exists and is not deleted (a tombstone of an erased author is
     * deleted), read from the database, not from the identity map.
     *
     * 2.13 (audit ZEU-v-I1): on PostgreSQL the read is `FOR SHARE`. Under READ COMMITTED a plain read does not wait for a
     * delete or an erasure that already tombstoned the row but has not committed (and the card's foreign key check only
     * takes `KEY SHARE`, which the tombstone `UPDATE` does not block), so the card could survive. `FOR SHARE` waits for
     * that transaction and then reads the committed tombstone. MySQL and MariaDB are not affected (the erasure's locks
     * hold the card's insert until it commits) and SQLite serialises writers, so they keep the plain read.
     */
    public function messageIsLive(int $messageId): bool
    {
        $table      = $this->getEntityManager()->getClassMetadata(ChatMessage::class)->getTableName();
        $connection = $this->getEntityManager()->getConnection();
        $lock       = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR SHARE' : '';

        return $connection->fetchOne('SELECT 1 FROM ' . $table . ' WHERE id = ? AND deleted_at IS NULL' . $lock, [$messageId], [ParameterType::INTEGER]) !== false;
    }

    /** The table name (with `doctrine.table_prefix`). */
    private function table(): string
    {
        return $this->getClassMetadata()->getTableName();
    }
}
