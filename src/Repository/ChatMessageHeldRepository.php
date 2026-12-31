<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Model\ChatChannelKey;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;

/**
 * 2.51 (spec 028): the texts a hold keeps, and which messages have any (a kept text, or a `held` file).
 *
 * @extends ServiceEntityRepository<ChatMessageHeld>
 */
class ChatMessageHeldRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine manager registry
     * @param ChatUserReferences $refs The user columns of the message table
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
    ) {
        parent::__construct($registry, ChatMessageHeld::class);
    }

    /**
     * The kept text of the deleted message with exactly this uuid; null when nothing is kept.
     */
    public function bodyOf(string $messageUuid): ?string
    {
        return ($this->rowsOf($messageUuid, ChatMessageHeld::BODY)[0] ?? null)?->getBody();
    }

    /**
     * The kept previous texts of the message with exactly this uuid, oldest first.
     *
     * @return list<ChatMessageHeld>
     */
    public function previousOf(string $messageUuid): array
    {
        return $this->rowsOf($messageUuid, ChatMessageHeld::PREVIOUS);
    }

    /**
     * The kept link previews of the message with exactly this uuid, oldest first.
     *
     * @return list<ChatMessageHeld>
     */
    public function previewsOf(string $messageUuid): array
    {
        return $this->rowsOf($messageUuid, ChatMessageHeld::PREVIEW);
    }

    /**
     * The hidden messages of this author (user reference): the expired ones a hold keeps, and those with a text or a
     * preview kept. Each counts once.
     */
    public function countMessagesOf(string $authorKey): int
    {
        return $this->countHidden($this->refs->field('m', 'author') . ' = :person', $this->refs->sqlValue($authorKey), 'h.authorKey = :key', $authorKey);
    }

    /**
     * countMessagesOf() for an imported guest author.
     */
    public function countMessagesOfGuest(int $guestId): int
    {
        return $this->countHidden('IDENTITY(m.guestAuthor) = :person', $guestId, 'EXISTS (SELECT 1 FROM ' . ChatMessage::class . ' g WHERE g = h.message AND IDENTITY(g.guestAuthor) = :key)', $guestId);
    }

    private function countHidden(string $written, mixed $person, string $kept, int|string $key): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()->select('COUNT(m.id)')->from(ChatMessage::class, 'm')
            ->where('(' . $written . ' AND IDENTITY(m.conversation) IN (' . ChatHeldShelf::DQL . '))')
            ->orWhere('m.id IN (SELECT IDENTITY(h.message) FROM ' . ChatMessageHeld::class . ' h WHERE ' . $kept . ')')
            ->setParameter('person', $person)->setParameter('key', $key)->setParameter('shelves', ChatHeldShelf::LIKE)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * The next messages, by id, that have anything kept (the release pass of `nowo:chat:purge`).
     *
     * @param int $after The last message id already read (0 for the start)
     * @param int $limit At most this many
     *
     * @return list<int>
     */
    public function messagesAfter(int $after, int $limit): array
    {
        $connection = $this->connection();
        $sql        = 'SELECT h.message_id AS id FROM ' . $this->getClassMetadata()->getTableName() . ' h WHERE h.message_id > ?'
            . ' UNION SELECT a.message_id AS id FROM ' . $this->tableOf(ChatAttachment::class) . ' a WHERE a.state = ? AND a.message_id > ? ORDER BY id';

        return array_values(array_map(intval(...), $connection->fetchFirstColumn(
            $connection->getDatabasePlatform()->modifyLimitQuery($sql, $limit),
            [$after, ChatAttachmentState::Held->value, $after],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
        )));
    }

    /**
     * Whether anything a hold kept is still stored: a hidden conversation, a kept text or a `held` file. Three existence
     * reads, each by an index and none in an empty table: `uniq_nowo_chat_conversation_channel`, the primary key of the
     * kept texts and `idx_nowo_chat_attachment_pending`. When they find nothing, the hidden conversations are looked for
     * once more without the range, whatever the sort order of the column: one pass over the conversations, so this is for
     * one call per run of `nowo:chat:purge` ({@see self::tracesIn()} reads by id).
     */
    public function traces(): bool
    {
        return $this->hiddenConversation()
            || $this->exists('SELECT h.id FROM ' . $this->getClassMetadata()->getTableName() . ' h ORDER BY h.id')
            || $this->exists('SELECT a.id FROM ' . $this->tableOf(ChatAttachment::class) . ' a WHERE a.state = ? AND a.message_id IS NOT NULL', [ChatAttachmentState::Held->value])
            || $this->hiddenConversation(false);
    }

    /**
     * traces() of these conversations only.
     *
     * @param list<int> $conversationIds
     */
    public function tracesIn(array $conversationIds): bool
    {
        foreach ($this->connection()->fetchFirstColumn('SELECT c.channel_key FROM ' . $this->tableOf(ChatConversation::class) . ' c WHERE c.id IN (?)', [$conversationIds], [ArrayParameterType::INTEGER]) as $key) {
            if (ChatChannelKey::isShelf((string) $key)) {
                return true;
            }
        }

        return $this->exists('SELECT h.id FROM ' . $this->getClassMetadata()->getTableName() . ' h INNER JOIN ' . $this->tableOf(ChatMessage::class) . ' m ON m.id = h.message_id WHERE m.conversation_id IN (?)', [$conversationIds], [ArrayParameterType::INTEGER])
            || $this->exists('SELECT a.id FROM ' . $this->tableOf(ChatAttachment::class) . ' a WHERE a.conversation_id IN (?) AND a.state = ? AND a.message_id IS NOT NULL', [$conversationIds, ChatAttachmentState::Held->value], [ArrayParameterType::INTEGER, ParameterType::STRING]);
    }

    /**
     * Whether there is a hidden conversation. LIKE cannot use the index on every platform and collation, so the read is
     * bounded by a range (the uuid after the prefix has only digits and a to f, which sort before g in the usual
     * collations); PHP compares the key exactly.
     */
    private function hiddenConversation(bool $range = true): bool
    {
        $connection = $this->connection();
        $rows       = $connection->iterateColumn(
            'SELECT c.channel_key FROM ' . $this->tableOf(ChatConversation::class) . ' c WHERE ' . ($range ? 'c.channel_key >= ? AND c.channel_key < ? AND ' : '') . 'c.channel_key LIKE ?',
            $range ? [ChatChannelKey::SHELF, ChatChannelKey::SHELF . 'g', ChatHeldShelf::LIKE] : [ChatHeldShelf::LIKE],
        );
        foreach ($rows as $key) {
            if (ChatChannelKey::isShelf((string) $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the query finds a row. A table that is not migrated yet has none (in a savepoint: a failed statement never
     * aborts the caller's unit).
     *
     * @param list<mixed> $parameters
     * @param list<mixed> $types
     */
    private function exists(string $sql, array $parameters = [], array $types = []): bool
    {
        $connection = $this->connection();
        try {
            return ChatKitSavepoint::write($this->getEntityManager(), static fn (): mixed => $connection->fetchOne($connection->getDatabasePlatform()->modifyLimitQuery($sql, 1), $parameters, $types)) !== false;
        } catch (TableNotFoundException) {
            return false;
        }
    }

    /**
     * Which of these messages have anything kept.
     *
     * @param list<int> $messageIds
     *
     * @return list<int>
     */
    public function among(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        return array_values(array_map(intval(...), $this->connection()->fetchFirstColumn(
            'SELECT h.message_id FROM ' . $this->getClassMetadata()->getTableName() . ' h WHERE h.message_id IN (?)'
            . ' UNION SELECT a.message_id FROM ' . $this->tableOf(ChatAttachment::class) . ' a WHERE a.message_id IN (?) AND a.state = ?',
            [$messageIds, $messageIds, ChatAttachmentState::Held->value],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER, ParameterType::STRING],
        )));
    }

    /**
     * The authors (user references; '' for none) of what is kept of the messages of these conversations, and the uploaders
     * of the kept files.
     *
     * @param list<int> $conversationIds
     *
     * @return list<string>
     */
    public function authorsIn(array $conversationIds): array
    {
        $texts = $this->createQueryBuilder('h')->select('DISTINCT h.authorKey')->innerJoin('h.message', 'm')
            ->where('IDENTITY(m.conversation) IN (:c)')->setParameter('c', $conversationIds)
            ->getQuery()->getSingleColumnResult();
        $files = $this->getEntityManager()->createQueryBuilder()->select('DISTINCT ' . $this->refs->identity('m', 'author') . ' AS author', $this->refs->identity('a', 'uploader') . ' AS uploader')
            ->from(ChatAttachment::class, 'a')->innerJoin('a.message', 'm')
            ->where('IDENTITY(m.conversation) IN (:c) AND a.state = :held')
            ->setParameter('c', $conversationIds)->setParameter('held', ChatAttachmentState::Held->value)
            ->getQuery()->getArrayResult();

        return array_values(array_unique(array_map(strval(...), [...$texts, ...array_column($files, 'author'), ...array_column($files, 'uploader')])));
    }

    /**
     * Deletes every kept text of these messages, inside the caller's unit of work.
     *
     * @param list<int> $messageIds
     *
     * @return int Rows deleted
     */
    public function deleteFor(array $messageIds): int
    {
        return $messageIds === [] ? 0 : $this->deleteRows($this->ids('IDENTITY(h.message) IN (:of)', $messageIds));
    }

    /**
     * Deletes every kept text of this author (user reference, compared byte for byte), inside the caller's unit of work.
     *
     * @return int Rows deleted
     */
    public function deleteOfAuthor(string $authorKey): int
    {
        return $this->deleteRows($this->ids('h.authorKey = :of', $authorKey));
    }

    /**
     * Deletes these rows by primary key: a delete by message or author would lock, on MySQL and MariaDB, the gap next to
     * what it looked for, and with it the kept texts other units of work are writing.
     *
     * @param list<int> $ids Row ids
     *
     * @return int Rows deleted
     */
    public function deleteRows(array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('h')->delete()->where('h.id IN (:ids)')->setParameter('ids', $chunk)->getQuery()->execute());
        }
        if ($deleted > 0) {
            ChatKitManagedRows::forgetGone($this->getEntityManager(), [ChatMessageHeld::class]);
        }

        return $deleted;
    }

    /**
     * What is kept of these messages: every text and preview with the author it had, every `held` file with its uploader.
     *
     * @param list<int> $messageIds
     *
     * @return array{texts: list<array{id: int, message: int, author: string}>, files: list<array{id: int, message: int, author: string}>} `author`: a user reference, '' for none
     */
    public function rowsIn(array $messageIds): array
    {
        if ($messageIds === []) {
            return ['texts' => [], 'files' => []]; // @codeCoverageIgnore
        }
        $row = static fn (array $row): array => ['id' => (int) $row['id'], 'message' => (int) $row['message'], 'author' => (string) $row['author']];

        return [
            'texts' => array_values(array_map($row, $this->createQueryBuilder('h')->select('h.id', 'IDENTITY(h.message) AS message', 'h.authorKey AS author')
                ->where('IDENTITY(h.message) IN (:ids)')->setParameter('ids', $messageIds)->orderBy('h.id', 'ASC')->getQuery()->getArrayResult())),
            'files' => array_values(array_map($row, $this->connection()->fetchAllAssociative(
                'SELECT a.id, a.message_id AS message, a.uploader_id AS author FROM ' . $this->tableOf(ChatAttachment::class) . ' a WHERE a.message_id IN (?) AND a.state = ? ORDER BY a.id',
                [$messageIds, ChatAttachmentState::Held->value],
                [ArrayParameterType::INTEGER, ParameterType::STRING],
            ))),
        ];
    }

    /**
     * Whether exactly this text is kept already as a previous one of the message.
     */
    public function hasPrevious(int $messageId, string $body): bool
    {
        $rows = $this->createQueryBuilder('h')->select('h.body')->where('IDENTITY(h.message) = :id AND h.kind = :kind AND h.body = :body')
            ->setParameter('id', $messageId)->setParameter('kind', ChatMessageHeld::PREVIOUS)->setParameter('body', $body)
            ->getQuery()->getSingleColumnResult();

        // A folding collation may match another text.
        return in_array($body, $rows, true);
    }

    /**
     * @param list<int>|string $of
     *
     * @return list<int>
     */
    private function ids(string $where, array|string $of): array
    {
        $rows = $this->createQueryBuilder('h')->select('h.id', 'h.authorKey AS author')->where($where)->setParameter('of', $of)->orderBy('h.id', 'ASC')->getQuery()->getArrayResult();

        // REQ-SEC-006: a folding collation may match a look-alike's reference.
        return array_values(array_map(static fn (array $row): int => (int) $row['id'], array_filter($rows, static fn (array $row): bool => is_array($of) || $row['author'] === $of)));
    }

    /**
     * Moves what is kept of a message to another one (a duplicate a history restore drops), inside the caller's unit.
     */
    public function move(int $from, int $to): void
    {
        $ids = $this->ids('IDENTITY(h.message) IN (:of)', [$from]);
        if ($ids === []) {
            return;
        }
        // The text of the dropped message is a previous one of the message that stays (which may be deleted later).
        ChatKitSavepoint::write($this->getEntityManager(), fn (): int|string => $this->connection()->executeStatement(
            'UPDATE ' . $this->getClassMetadata()->getTableName() . ' SET message_id = ?, kind = CASE WHEN kind = ? THEN ? ELSE kind END WHERE id IN (?)',
            [$to, ChatMessageHeld::BODY, ChatMessageHeld::PREVIOUS, $ids],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ArrayParameterType::INTEGER],
        ));
        // The statement bypassed the manager: a row it holds would still point at the dropped message.
        ChatKitManagedRows::refreshManaged($this->getEntityManager(), ChatMessageHeld::class);
    }

    /**
     * @return list<ChatMessageHeld>
     */
    private function rowsOf(string $messageUuid, string $kind): array
    {
        /** @var list<ChatMessageHeld> $rows */
        $rows = $this->createQueryBuilder('h')->addSelect('m')->innerJoin('h.message', 'm')
            ->where('m.uuid = :uuid AND h.kind = :kind')
            ->setParameter('uuid', $messageUuid)->setParameter('kind', $kind)
            ->orderBy('h.id', 'ASC')
            ->getQuery()->getResult();

        // REQ-SEC-006: a folding collation may match a look-alike uuid.
        return array_values(array_filter($rows, static fn (ChatMessageHeld $row): bool => $row->getMessage()->getUuid() === $messageUuid));
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * @param class-string $class
     */
    private function tableOf(string $class): string
    {
        return $this->getEntityManager()->getClassMetadata($class)->getTableName();
    }
}
