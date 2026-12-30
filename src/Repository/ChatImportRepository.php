<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Entity\ChatImport;

/**
 * 2.25 (spec 011): import runs. Lookups by key or uuid are re-checked byte for byte in PHP (house rule LQ).
 *
 * @extends ServiceEntityRepository<ChatImport>
 */
class ChatImportRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatImport::class);
    }

    /**
     * The run of a (scope, source, run key); null when none.
     *
     * @param string $scopeKey The scope
     * @param string $source The source
     * @param string $runKey The host's run key
     */
    public function findRun(string $scopeKey, string $source, string $runKey): ?ChatImport
    {
        foreach ($this->findBy(['scopeKey' => $scopeKey, 'source' => $source, 'runKey' => $runKey]) as $run) {
            if ($run->getScopeKey() === $scopeKey && $run->getSource() === $source && $run->getRunKey() === $runKey) {
                return $run;
            }
        }

        return null;
    }

    /**
     * The run of a uuid; null when none.
     *
     * @param string $uuid The run's public id
     */
    public function findOneByUuid(string $uuid): ?ChatImport
    {
        $run = $uuid === '' ? null : $this->findOneBy(['uuid' => $uuid]);

        return $run instanceof ChatImport && $run->getUuid() === $uuid ? $run : null;
    }

    /**
     * Takes the run's lease for one call (one short statement): free, expired, or already this token's.
     *
     * @param ChatImport $run The run
     * @param string $token The call's token
     * @param DateTimeImmutable $now Now
     * @param DateTimeImmutable $until Until when
     * @param bool $call 2.50: a facade call (records `last_call_at`); false for the sweep, which is no use of the run
     *
     * @return bool Whether the lease is this call's now (false too for a finished run)
     *
     * @internal ChatKit's import facade and sweep only (2.50 added `$call`)
     */
    public function claimLease(ChatImport $run, string $token, DateTimeImmutable $now, DateTimeImmutable $until, bool $call = true): bool
    {
        $metadata = $this->getClassMetadata();
        $update   = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->update($metadata->getTableName());
        if ($call) {
            $update->set($metadata->getColumnName('lastCallAt'), ':now');
        }

        return $update
            ->set($metadata->getColumnName('leaseOwner'), ':token')
            ->set($metadata->getColumnName('leaseUntil'), ':until')
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->andWhere($metadata->getColumnName('leaseUntil') . ' IS NULL OR ' . $metadata->getColumnName('leaseUntil') . ' < :now OR ' . $metadata->getColumnName('leaseOwner') . ' = :token')
            // 2.50: only a running run is claimed.
            ->andWhere($metadata->getColumnName('state') . ' = :running')
            ->setParameter('running', ChatImport::RUNNING)
            ->setParameter('token', $token)
            ->setParameter('until', $until, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $run->getId())
            ->executeStatement() === 1;
    }

    /**
     * 2.50 (audit ZRW-L3): extends the lease this token still holds on a running run (the sweep, between channels).
     *
     * @param ChatImport $run The run
     * @param string $token The holder's token
     * @param DateTimeImmutable $until Until when
     *
     * @return bool Whether the token still holds the lease (false: it expired and was taken, or was freed)
     *
     * @internal ChatKit's import sweep only
     */
    public function renewLease(ChatImport $run, string $token, DateTimeImmutable $until): bool
    {
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $held       = $metadata->getSingleIdentifierColumnName() . ' = :id AND ' . $metadata->getColumnName('leaseOwner') . ' = :token AND ' . $metadata->getColumnName('state') . ' = :running';
        $connection->createQueryBuilder()
            ->update($metadata->getTableName())
            ->set($metadata->getColumnName('leaseUntil'), ':until')
            ->where($held)
            ->setParameter('until', $until, Types::DATETIME_IMMUTABLE)
            ->setParameter('token', $token)
            ->setParameter('running', ChatImport::RUNNING)
            ->setParameter('id', $run->getId())
            ->executeStatement();

        // Asked, not counted: MySQL counts changed rows only (a renewal within the same second changes none).
        return $connection->createQueryBuilder()
            ->select('1')
            ->from($metadata->getTableName())
            ->where($held)
            ->setParameter('token', $token)
            ->setParameter('running', ChatImport::RUNNING)
            ->setParameter('id', $run->getId())
            ->executeQuery()
            ->fetchOne() !== false;
    }

    /**
     * 2.50 (CK-IMPORT-SWEEP): one page of running runs after an id, by id (bounded; the sweep's candidates).
     *
     * @param int $afterId The last id of the previous page (0: the first page)
     * @param int $limit The page size
     *
     * @return list<ChatImport>
     */
    public function runningAfter(int $afterId, int $limit): array
    {
        /** @var list<ChatImport> $runs */
        $runs = $this->createQueryBuilder('r')
            ->where('r.state = :running AND r.id > :after')
            ->setParameter('running', ChatImport::RUNNING)
            ->setParameter('after', $afterId)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults($limit)
            // Read from the rows, not a copy the manager holds (a lease taken or freed by statement meanwhile).
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $runs;
    }

    /**
     * Frees the run's lease when this token holds it.
     *
     * @param ChatImport $run The run
     * @param string $token The call's token
     */
    public function releaseLease(ChatImport $run, string $token): void
    {
        $metadata = $this->getClassMetadata();
        $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->update($metadata->getTableName())
            ->set($metadata->getColumnName('leaseOwner'), 'NULL')
            ->set($metadata->getColumnName('leaseUntil'), 'NULL')
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->andWhere($metadata->getColumnName('leaseOwner') . ' = :token')
            ->setParameter('token', $token)
            ->setParameter('id', $run->getId())
            ->executeStatement();
    }

    /**
     * 2.51 (audit ZRW-v-L2), inside a unit of work: locks the run's row and tells whether it still runs under this lease.
     * A lease past its time that nobody took is still this call's.
     *
     * @param ChatImport $run The run
     * @param string $token The lease's token
     *
     * @return string|null Null when it does; the run's state when another call took the lease or the run ended
     */
    public function lockLeased(ChatImport $run, string $token): ?string
    {
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $read       = static fn (string $column): QueryBuilder => $connection->createQueryBuilder()->select($metadata->getColumnName($column))->from($metadata->getTableName())
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')->setParameter('id', $run->getId());
        $owner = ChatKitRowLock::fetchOne($connection, $read('leaseOwner'));
        $state = (string) ChatKitRowLock::fetchOne($connection, $read('state'));

        return $owner === $token && $state === ChatImport::RUNNING ? null : $state;
    }
}
