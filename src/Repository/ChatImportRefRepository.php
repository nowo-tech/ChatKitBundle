<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Entity\ChatImportRef;

use function array_chunk;
use function array_keys;
use function array_values;

/**
 * 2.25 (spec 011, Q-I-1): the external id mappings. One batched lookup per chunk; every row is re-checked byte for
 * byte in PHP (house rule LQ).
 *
 * @extends ServiceEntityRepository<ChatImportRef>
 */
class ChatImportRefRepository extends ServiceEntityRepository
{
    /** The most external ids of one `IN` list. */
    public const int BATCH = 500;

    /**
     * @param ManagerRegistry $registry Doctrine
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatImportRef::class);
    }

    /**
     * The row ids the external ids map to (one query per BATCH ids; none for an empty list).
     *
     * @param string $scopeKey The scope
     * @param string $kind `channel`, `message` or `file`
     * @param int $containerId 0 for channels, the conversation id otherwise
     * @param list<string> $externalIds The external ids
     *
     * @return array<string, int> externalId => target id (unknown ids are left out)
     */
    public function targets(string $scopeKey, string $kind, int $containerId, array $externalIds): array
    {
        $wanted = [];
        foreach ($externalIds as $id) {
            $wanted[$id] = true;
        }
        $found = [];
        foreach (array_chunk(array_keys($wanted), self::BATCH) as $ids) {
            $rows = $this->createQueryBuilder('r')
                ->select('r.scopeKey AS scope, r.externalId AS ext, r.targetId AS target')
                ->where('r.scopeKey = :scope AND r.kind = :kind AND r.containerId = :container AND r.externalId IN (:ids)')
                ->setParameter('scope', $scopeKey)
                ->setParameter('kind', $kind)
                ->setParameter('container', $containerId)
                ->setParameter('ids', array_values($ids), ArrayParameterType::STRING)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                /** @var array{scope: string, ext: string, target: int|string} $row */
                if ($row['scope'] === $scopeKey && isset($wanted[$row['ext']])) {
                    $found[$row['ext']] = (int) $row['target'];
                }
            }
        }

        return $found;
    }

    /**
     * Deletes the mappings of a container (a discarded channel's messages).
     *
     * @param string $kind The kind
     * @param int $containerId The container
     */
    public function deleteContainer(string $kind, int $containerId): int
    {
        return (int) $this->createQueryBuilder('r')->delete()
            ->where('r.kind = :kind AND r.containerId = :container')
            ->setParameter('kind', $kind)
            ->setParameter('container', $containerId)
            ->getQuery()
            ->execute();
    }

    /**
     * Deletes the mappings of some targets.
     *
     * @param string $kind The kind
     * @param list<int> $targetIds The row ids
     */
    public function deleteTargets(string $kind, array $targetIds): int
    {
        $deleted = 0;
        foreach (array_chunk($targetIds, self::BATCH) as $ids) {
            $deleted += (int) $this->createQueryBuilder('r')->delete()
                ->where('r.kind = :kind AND r.targetId IN (:ids)')
                ->setParameter('kind', $kind)
                ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
                ->getQuery()
                ->execute();
        }

        return $deleted;
    }
}
