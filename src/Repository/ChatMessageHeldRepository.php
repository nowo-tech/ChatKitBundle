<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;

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
     * The messages of this author (user reference, compared byte for byte) with a text or a preview kept.
     */
    public function countMessagesOf(string $authorKey): int
    {
        return (int) $this->createQueryBuilder('h')->select('COUNT(DISTINCT h.message)')->where('h.authorKey = :key')->setParameter('key', $authorKey)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * The messages of this imported guest author with a text or a preview kept.
     */
    public function countMessagesOfGuest(int $guestId): int
    {
        return (int) $this->createQueryBuilder('h')->select('COUNT(DISTINCT h.message)')->innerJoin('h.message', 'm')
            ->where('IDENTITY(m.guestAuthor) = :guest')->setParameter('guest', $guestId)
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
     * The authors (user references; '' for none) of the messages of a conversation that have anything kept.
     *
     * @return list<string>
     */
    public function authorsIn(int $conversationId): array
    {
        $texts = $this->createQueryBuilder('h')->select('DISTINCT h.authorKey')->innerJoin('h.message', 'm')
            ->where('IDENTITY(m.conversation) = :c')->setParameter('c', $conversationId)
            ->getQuery()->getSingleColumnResult();
        $files = $this->getEntityManager()->createQueryBuilder()->select('DISTINCT ' . $this->refs->identity('m', 'author'))
            ->from(ChatAttachment::class, 'a')->innerJoin('a.message', 'm')
            ->where('IDENTITY(m.conversation) = :c AND a.state = :held')
            ->setParameter('c', $conversationId)->setParameter('held', ChatAttachmentState::Held->value)
            ->getQuery()->getSingleColumnResult();

        return array_values(array_unique(array_map(strval(...), [...$texts, ...$files])));
    }

    /**
     * The author each of these messages had when something of it was kept (it outlives the message's author column).
     *
     * @param list<int> $messageIds
     *
     * @return array<int, string> message id => user reference
     */
    public function authorsOf(array $messageIds): array
    {
        $authors = [];
        foreach ($messageIds === [] ? [] : $this->createQueryBuilder('h')->select('IDENTITY(h.message) AS m', 'h.authorKey AS k')
            ->where('IDENTITY(h.message) IN (:ids) AND h.authorKey IS NOT NULL')->setParameter('ids', $messageIds)
            ->getQuery()->getArrayResult() as $row) {
            $authors[(int) $row['m']] = (string) $row['k'];
        }

        return $authors;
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
        if ($messageIds === []) {
            return 0;
        }
        $deleted = (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('h')->delete()->where('IDENTITY(h.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute());
        ChatKitManagedRows::forgetGone($this->getEntityManager(), [ChatMessageHeld::class]);

        return $deleted;
    }

    /**
     * Moves what is kept of a message to another one (a duplicate a history restore drops), inside the caller's unit.
     */
    public function move(int $from, int $to): void
    {
        ChatKitSavepoint::write($this->getEntityManager(), fn (): int|string => $this->connection()->executeStatement(
            'UPDATE ' . $this->getClassMetadata()->getTableName() . ' SET message_id = ? WHERE message_id = ?',
            [$to, $from],
            [ParameterType::INTEGER, ParameterType::INTEGER],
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
