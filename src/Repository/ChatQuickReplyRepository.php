<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;

/**
 * A user's quick replies (1.11).
 *
 * @extends ServiceEntityRepository<ChatQuickReply>
 */
class ChatQuickReplyRepository extends ServiceEntityRepository
{
    /**
     * Builds the repository for ChatQuickReply entities.
     *
     * @param ManagerRegistry $registry Doctrine manager registry
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
        private readonly ?TransactionRunnerInterface $transactions = null,
    ) {
        parent::__construct($registry, ChatQuickReply::class);
    }

    /**
     * The user's quick replies, by title.
     *
     * @param ChatUserInterface $user The owner
     * @param bool $lock 2.35 (audit ZOX-L4): a locking read (shared row locks, inside a transaction that holds the
     *                   person's settings row lock), which sees the latest committed rows whatever the snapshot
     *
     * @return list<ChatQuickReply> The snippets
     */
    public function forUser(ChatUserInterface $user, bool $lock = false): array
    {
        $query = $this->createQueryBuilder('q')
            ->where($this->refs->field('q', 'user') . ' = :user')
            ->setParameter('user', $this->refs->value($user))
            ->orderBy('q.title', 'ASC')
            ->addOrderBy('q.id', 'ASC')
            // 1.30 (Beacon spec 239): bounded read; the API keeps a person at MAX_PER_USER snippets.
            ->setMaxResults(ChatQuickReply::MAX_PER_USER)
            ->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_READ);
        }
        /** @var list<ChatQuickReply> $rows */
        $rows = $query->getResult();

        // REQ-SEC-006 item 2: exactly this user's rows (a folding collation may return a look-alike's).
        return array_values(array_filter($rows, static fn (ChatQuickReply $row): bool => ChatUserReferences::same($row->getUser(), $user)));
    }

    /**
     * One of the user's quick replies (never someone else's).
     *
     * @param ChatUserInterface $user The owner
     * @param int $id The snippet id
     *
     * @return ChatQuickReply|null The snippet
     */
    public function findOwned(ChatUserInterface $user, int $id): ?ChatQuickReply
    {
        $row = $this->findOneBy(['id' => $id] + $this->refs->criteria('user', $user));

        return $row instanceof ChatQuickReply && ChatUserReferences::same($row->getUser(), $user) ? $row : null;
    }

    /**
     * Stores a new or changed snippet.
     *
     * @param ChatQuickReply $reply The snippet
     */
    public function save(ChatQuickReply $reply): void
    {
        $manager = $this->getEntityManager();
        // 1.30: one unit of work through ChatKit's runner.
        ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, static function () use ($manager, $reply): void {
            $manager->persist($reply);
        });
    }

    /**
     * Deletes a snippet.
     *
     * @param ChatQuickReply $reply The snippet
     */
    public function remove(ChatQuickReply $reply): void
    {
        $manager = $this->getEntityManager();
        ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, static function () use ($manager, $reply): void {
            // @igor-ignore - Unit of work of this call (the runner discards it on failure), not worker state.
            $manager->remove(ChatKitWrites::attach($manager, $reply));
        });
    }

    /**
     * 2.34 (client API): one of the user's quick replies read again with a write lock, inside the caller's unit of work
     * (ChatUserSettingsRepository::locked()); null when it is gone or someone else's.
     *
     * @param ChatUserInterface $user The owner
     * @param int $id The snippet id
     *
     * @return ChatQuickReply|null The snippet
     */
    public function lockOwned(ChatUserInterface $user, int $id): ?ChatQuickReply
    {
        $row = $this->getEntityManager()->getUnitOfWork()->getEntityPersister(ChatQuickReply::class)
            ->load(['id' => $id] + $this->refs->criteria('user', $user), null, null, [Query::HINT_REFRESH => true], LockMode::PESSIMISTIC_WRITE, 1);

        return $row instanceof ChatQuickReply && ChatUserReferences::same($row->getUser(), $user) ? $row : null;
    }

    /**
     * 2.34 (client API): writes a new snippet inside the caller's unit of work and flushes it, so its id is known before
     * the unit ends (the `Idempotency-Key` records it).
     *
     * @param ChatQuickReply $reply The new snippet
     *
     * @return int Its id
     */
    public function insertInUnit(ChatQuickReply $reply): int
    {
        $manager = $this->getEntityManager();
        $manager->persist($reply);
        $manager->flush();

        return (int) $reply->getId();
    }

    /**
     * 2.34 (client API): deletes a snippet (read with lockOwned()) inside the caller's unit of work.
     *
     * @param ChatQuickReply $reply The snippet
     */
    public function removeInUnit(ChatQuickReply $reply): void
    {
        // @igor-ignore - Unit of work of this call (the runner discards it on failure), not worker state.
        $this->getEntityManager()->remove($reply);
    }
}
