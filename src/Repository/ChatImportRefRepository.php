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
use function array_flip;
use function array_intersect_key;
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
     * 2.47: inside a discard's unit of work, turns the channel mappings of an imported direct conversation (`channel`,
     * or `trash_channel` when it was in the trash) into `channel_gone` tombstones (an UPDATE only: no insert).
     *
     * @param int $channelId The channel row id
     *
     * @return int Rows turned into tombstones
     */
    public function tombstone(int $channelId): int
    {
        return (int) $this->createQueryBuilder('r')->update()
            ->set('r.kind', ':gone')->set('r.containerId', '0')
            ->where('r.kind IN (:kinds) AND r.targetId = :channel')
            ->setParameter('gone', ChatImportRef::CHANNEL_GONE)
            ->setParameter('kinds', [ChatImportRef::CHANNEL, ChatImportRef::TRASHED_CHANNEL], ArrayParameterType::STRING)
            ->setParameter('channel', $channelId)
            ->getQuery()
            ->execute();
    }

    /**
     * 2.47: whether a source key belongs to an imported direct conversation the host discarded.
     *
     * @param string $scopeKey The run's scope
     * @param string $externalKey The source's channel key
     */
    public function isGone(string $scopeKey, string $externalKey): bool
    {
        $ref = $this->findOneBy(['scopeKey' => $scopeKey, 'kind' => ChatImportRef::CHANNEL_GONE, 'containerId' => 0, 'externalId' => $externalKey]);

        return $ref instanceof ChatImportRef && $ref->getExternalId() === $externalKey && $ref->getScopeKey() === $scopeKey;
    }

    /**
     * 2.40 (spec 025, D4): parks the channel mappings of a channel put in the trash, inside the delete's unit of work:
     * its `channel` rows become `trash_channel` rows of the channel (the key is free for a new import), its
     * `channel_was` rows `trash_was` rows.
     *
     * @param int $channelId The channel row id
     *
     * @return int Rows parked
     */
    public function park(int $channelId): int
    {
        $parked = (int) $this->createQueryBuilder('r')->update()
            ->set('r.kind', ':parked')->set('r.containerId', ':channel')
            ->where('r.kind = :kind AND r.containerId = 0 AND r.targetId = :channel')
            ->setParameter('parked', ChatImportRef::TRASHED_CHANNEL)
            ->setParameter('kind', ChatImportRef::CHANNEL)
            ->setParameter('channel', $channelId)
            ->getQuery()
            ->execute();

        return $parked + (int) $this->createQueryBuilder('r')->update()
            ->set('r.kind', ':parked')
            ->where('r.kind = :kind AND r.targetId = :channel')
            ->setParameter('parked', ChatImportRef::TRASHED_WAS)
            ->setParameter('kind', ChatImportRef::CHANNEL_WAS)
            ->setParameter('channel', $channelId)
            ->getQuery()
            ->execute();
    }

    /**
     * 2.40 (spec 025, D4): inside a restore's unit of work, binds the parked mappings of the channel again where the
     * key is still free (no `channel` mapping holds it now); the others are deleted. A mapping written meanwhile by a
     * concurrent import makes the unique key refuse the restore's flush (the caller retries and then drops it).
     *
     * @param string $scopeKey The channel's scope
     * @param int $channelId The channel row id
     *
     * @return array{rebound: int, dropped: int}
     */
    public function rebind(string $scopeKey, int $channelId): array
    {
        $rebound = 0;
        $dropped = 0;
        foreach ($this->findBy(['kind' => ChatImportRef::TRASHED_CHANNEL, 'containerId' => $channelId], ['id' => 'ASC']) as $ref) {
            if ($ref->getScopeKey() === $scopeKey && !$this->channelRef($scopeKey, ['externalId' => $ref->getExternalId()]) instanceof ChatImportRef) {
                $ref->park(ChatImportRef::CHANNEL, 0);
                ++$rebound;

                continue;
            }
            $this->getEntityManager()->remove($ref);
            ++$dropped;
        }
        foreach ($this->findBy(['kind' => ChatImportRef::TRASHED_WAS, 'targetId' => $channelId], ['id' => 'ASC']) as $ref) {
            $ref->park(ChatImportRef::CHANNEL_WAS, $ref->getContainerId());
            ++$rebound;
        }

        return ['rebound' => $rebound, 'dropped' => $dropped];
    }

    /**
     * 2.40 (spec 025): the purge's last unit: every mapping of a purged channel (parked rows, `channel_was` rows that
     * name it, its messages).
     *
     * @param int $channelId The channel row id
     * @param int $conversationId Its conversation id
     *
     * @return int Rows deleted
     */
    public function deleteChannel(int $channelId, int $conversationId): int
    {
        $deleted = $this->deleteContainer(ChatImportRef::MESSAGE, $conversationId) + $this->deleteContainer(ChatImportRef::TRASHED_CHANNEL, $channelId);

        return $deleted + (int) $this->createQueryBuilder('r')->delete()
            ->where('r.kind IN (:kinds) AND r.targetId = :channel')
            ->setParameter('kinds', [ChatImportRef::TRASHED_WAS, ChatImportRef::CHANNEL_WAS, ChatImportRef::CHANNEL], ArrayParameterType::STRING)
            ->setParameter('channel', $channelId)
            ->getQuery()
            ->execute();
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
     * 2.51: forgets the mapping of these source ids in a conversation (their message is gone).
     *
     * @param list<string> $externalIds
     *
     * @return int Rows deleted
     */
    public function deleteMessages(string $scopeKey, int $conversationId, array $externalIds): int
    {
        $stale = array_intersect_key($this->targets($scopeKey, ChatImportRef::MESSAGE, $conversationId, $externalIds), array_flip($externalIds));

        return $stale === [] ? 0 : (int) $this->createQueryBuilder('r')->delete()
            ->where('r.scopeKey = :scope AND r.kind = :kind AND r.containerId = :container AND r.targetId IN (:targets)')
            ->setParameter('scope', $scopeKey)
            ->setParameter('kind', ChatImportRef::MESSAGE)
            ->setParameter('container', $conversationId)
            ->setParameter('targets', array_values($stale))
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
