<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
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
     *
     * @return bool Whether the lease is this call's now
     */
    public function claimLease(ChatImport $run, string $token, DateTimeImmutable $now, DateTimeImmutable $until): bool
    {
        $metadata = $this->getClassMetadata();

        return $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->update($metadata->getTableName())
            ->set($metadata->getColumnName('leaseOwner'), ':token')
            ->set($metadata->getColumnName('leaseUntil'), ':until')
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->andWhere($metadata->getColumnName('leaseUntil') . ' IS NULL OR ' . $metadata->getColumnName('leaseUntil') . ' < :now OR ' . $metadata->getColumnName('leaseOwner') . ' = :token')
            ->setParameter('token', $token)
            ->setParameter('until', $until, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $run->getId())
            ->executeStatement() === 1;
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
}
