<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportRef;

use function array_chunk;
use function array_keys;
use function array_map;
use function array_values;
use function intval;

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
     * 2.39 (spec 024): the mappings of the external ids in some containers (one query per BATCH ids, through the unique
     * key; none for an empty list).
     *
     * @param string $scopeKey The scope
     * @param string $kind `channel`, `message` or `file`
     * @param list<int> $containerIds The containers (conversation ids)
     * @param list<string> $externalIds The external ids
     *
     * @return array<string, array<int, int>> externalId => [container id => target id] (unknown ids are left out)
     */
    public function targetsIn(string $scopeKey, string $kind, array $containerIds, array $externalIds): array
    {
        $wanted = [];
        foreach ($externalIds as $id) {
            $wanted[$id] = true;
        }
        $found = [];
        foreach (array_chunk(array_keys($wanted), self::BATCH) as $ids) {
            $rows = $this->createQueryBuilder('r')
                ->select('r.scopeKey AS scope, r.externalId AS ext, r.containerId AS container, r.targetId AS target')
                ->where('r.scopeKey = :scope AND r.kind = :kind AND r.containerId IN (:containers) AND r.externalId IN (:ids)')
                ->setParameter('scope', $scopeKey)
                ->setParameter('kind', $kind)
                ->setParameter('containers', $containerIds, ArrayParameterType::INTEGER)
                ->setParameter('ids', array_map('strval', $ids), ArrayParameterType::STRING)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                /** @var array{scope: string, ext: string, container: int|string, target: int|string} $row */
                if ($row['scope'] === $scopeKey && isset($wanted[$row['ext']])) {
                    $found[$row['ext']][(int) $row['container']] = (int) $row['target'];
                }
            }
        }

        return $found;
    }

    /**
     * 2.39 (spec 024): the channel row ids a channel key pointed at before (its `channel_was` rows).
     *
     * @param string $scopeKey The scope
     * @param string $externalKey The channel key
     *
     * @return list<int>
     */
    public function previousChannels(string $scopeKey, string $externalKey): array
    {
        $ids = [];
        foreach ($this->findBy(['scopeKey' => $scopeKey, 'kind' => ChatImportRef::CHANNEL_WAS, 'externalId' => $externalKey]) as $ref) {
            if ($ref->getScopeKey() === $scopeKey && $ref->getExternalId() === $externalKey) {
                $ids[] = $ref->getTargetId();
            }
        }

        return $ids;
    }

    /**
     * 2.39 (spec 024, audit ZPE-L4): the `channel_was` row a run wrote when it moved the key away from a channel (the
     * channel to point the key back at when that run's target is discarded); null when the run moved nothing.
     *
     * @param string $scopeKey The scope
     * @param string $externalKey The channel key
     * @param ChatImport $run The run
     */
    public function movedBy(string $scopeKey, string $externalKey, ChatImport $run): ?ChatImportRef
    {
        return $this->findOneBy(['scopeKey' => $scopeKey, 'kind' => ChatImportRef::CHANNEL_WAS, 'externalId' => $externalKey, 'import' => $run]);
    }

    /**
     * 2.39 (spec 024, audit ZPE-L2): the message rows a run wrote into a conversation (its own mappings, placeholders
     * included), the only rows a discard of a delta deletes.
     *
     * @param ChatImport $run The run
     * @param int $containerId The conversation id
     *
     * @return list<int>
     */
    public function messagesWrittenBy(ChatImport $run, int $containerId): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('r')->select('r.targetId')
            ->where('r.kind = :kind AND r.containerId = :container AND r.import = :run')
            ->setParameter('kind', ChatImportRef::MESSAGE)
            ->setParameter('container', $containerId)
            ->setParameter('run', $run)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * 2.39 (spec 024): the channel mapping of an external key, or the one pointing at a channel row; null when none.
     *
     * @param string $scopeKey The scope
     * @param array{externalId?: string, targetId?: int} $by One criterion
     */
    public function channelRef(string $scopeKey, array $by): ?ChatImportRef
    {
        return $this->findOneBy(['scopeKey' => $scopeKey, 'kind' => ChatImportRef::CHANNEL, 'containerId' => 0, ...$by]);
    }

    /**
     * 2.39 (spec 024): locks an existing mapping row (FOR UPDATE by its id; never a range) and answers its target as
     * stored now (read by the locking query itself); null when the row is gone.
     *
     * @param ChatImportRef $ref A managed mapping
     */
    public function lockTarget(ChatImportRef $ref): ?int
    {
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $target     = ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
            ->select('target_id')
            ->from($metadata->getTableName())
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->setParameter('id', (int) $ref->getId(), ParameterType::INTEGER));

        return $target === false || $target === null ? null : (int) $target;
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
