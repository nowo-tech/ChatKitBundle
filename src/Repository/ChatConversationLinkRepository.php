<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;

use function count;

/**
 * 1.19: the pinned links of a conversation.
 *
 * @extends ServiceEntityRepository<ChatConversationLink>
 */
class ChatConversationLinkRepository extends ServiceEntityRepository
{
    /** 1.30: the most pinned links one conversation lists (the largest `links.max_pinned`). */
    public const int MAX_PINNED = 200;

    /**
     * Builds the repository for ChatConversationLink entities.
     *
     * @param ManagerRegistry $registry Doctrine manager registry
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
    ) {
        parent::__construct($registry, ChatConversationLink::class);
    }

    /**
     * The pinned links of a conversation, oldest first (their authors fetched in the same query).
     *
     * @param ChatConversation $conversation The conversation
     *
     * @return list<ChatConversationLink>
     */
    public function forConversation(ChatConversation $conversation): array
    {
        $qb = $this->createQueryBuilder('l');
        $this->refs->join($qb, 'l.createdBy', 'author');

        return $qb->where('l.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->orderBy('l.id', 'ASC')
            // 1.30 (Beacon spec 239): bounded read; `links.max_pinned` is at most MAX_PINNED under a row lock.
            ->setMaxResults(self::MAX_PINNED)
            ->getQuery()
            ->getResult();
    }

    /**
     * Number of pinned links of a conversation.
     *
     * @param ChatConversation $conversation The conversation
     *
     * @return int The count
     */
    public function countFor(ChatConversation $conversation): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * 2.35 (audit ZOX-L4): the number of pinned links of a conversation read with a shared row lock, inside a transaction
     * that holds the conversation's row lock. A locking read sees the latest committed rows whatever the transaction's
     * snapshot (MySQL/MariaDB REPEATABLE READ take it at the first plain read). The ids are read (PostgreSQL refuses
     * `FOR SHARE` with an aggregate), at most MAX_PINNED + 1.
     *
     * @param ChatConversation $conversation The conversation (locked by the caller)
     *
     * @return int The count
     */
    public function countLocked(ChatConversation $conversation): int
    {
        return count($this->createQueryBuilder('l')
            ->select('l.id')
            ->where('l.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->setMaxResults(self::MAX_PINNED + 1)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->getSingleColumnResult());
    }

    /**
     * 2.35 (audit ZOX-L4): one pinned link of the conversation read with a write lock and refreshed (the row as committed
     * now), inside a transaction that holds the conversation's row lock.
     *
     * @param ChatConversation $conversation The conversation (locked by the caller)
     * @param string $uuid The link's public id
     *
     * @return ChatConversationLink|null The link, or null when it is gone or not one of the conversation's
     */
    public function lockOneInConversation(ChatConversation $conversation, string $uuid): ?ChatConversationLink
    {
        $row = $this->getEntityManager()->getUnitOfWork()->getEntityPersister(ChatConversationLink::class)
            ->load(['conversation' => $conversation, 'uuid' => $uuid], null, null, [Query::HINT_REFRESH => true], LockMode::PESSIMISTIC_WRITE, 1);

        return $row instanceof ChatConversationLink && $row->getUuid() === $uuid ? $row : null;
    }

    /**
     * Deletes pinned links not changed since the cutoff (the last change, else the creation), in a bounded batch, for the
     * retention purge (1.19, audit FZ-L3).
     *
     * @param DateTimeImmutable $cutoff Links last changed before this go
     * @param int $batchSize Maximum links per call
     *
     * @return int Links deleted
     */
    public function purgeOlderThan(DateTimeImmutable $cutoff, int $batchSize): int
    {
        $ids = $this->createQueryBuilder('l')
            ->select('l.id')
            ->where('(l.updatedAt IS NULL AND l.createdAt < :cutoff) OR l.updatedAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->setMaxResults($batchSize)
            ->getQuery()
            ->getSingleColumnResult();
        if ($ids === []) {
            return 0;
        }

        $deleted = (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('l')
            ->delete()
            ->where('l.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // 2.0: purged rows the manager held are forgotten (the DQL delete bypassed it).
        ChatKitManagedRows::forgetGone($this->getEntityManager(), [ChatConversationLink::class]);

        return $deleted;
    }

    /**
     * One pinned link of the conversation by its public id.
     *
     * @param ChatConversation $conversation The conversation
     * @param string $uuid The link's public id
     *
     * @return ChatConversationLink|null The link, or null when it is not one of the conversation's
     */
    public function findOneInConversation(ChatConversation $conversation, string $uuid): ?ChatConversationLink
    {
        return $this->findOneBy(['conversation' => $conversation, 'uuid' => $uuid]);
    }
}
