<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;

/**
 * 2.25 (spec 011): the channels of import runs.
 *
 * @extends ServiceEntityRepository<ChatImportChannel>
 */
class ChatImportChannelRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatImportChannel::class);
    }

    /**
     * The row of a channel in a run; null when the run never upserted it.
     *
     * @param ChatImport $run The run
     * @param ChatChannel $channel The channel
     */
    public function findFor(ChatImport $run, ChatChannel $channel): ?ChatImportChannel
    {
        return $this->findOneBy(['import' => $run, 'channel' => $channel]);
    }

    /**
     * The channels of a run, with their channel rows (one query).
     *
     * @param ChatImport $run The run
     *
     * @return list<ChatImportChannel>
     */
    public function findByRun(ChatImport $run): array
    {
        /* @var list<ChatImportChannel> */
        return $this->createQueryBuilder('ic')
            ->addSelect('ch', 'c')
            ->join('ic.channel', 'ch')
            ->join('ch.conversation', 'c')
            ->where('ic.import = :run')
            ->setParameter('run', $run)
            ->orderBy('ic.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * 2.45: whether a run is importing into the channel now (state `importing`): the marker of a `merge`, which leaves
     * the channel visible (not `importing`), so one kept channel still has one run at a time.
     *
     * @param ChatChannel $channel The channel
     */
    public function hasOpenRun(ChatChannel $channel): bool
    {
        return $this->createQueryBuilder('ic')
            ->select('ic.id')
            ->where('ic.channel = :channel AND ic.state = :importing')
            ->setParameter('channel', $channel)
            ->setParameter('importing', ChatImportChannel::IMPORTING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    /**
     * 2.39 (spec 024): whether an import created the channel (a run row `created`, or one written before 2.39); false
     * for a channel that only ever received imports as a target (it is kept as it is).
     *
     * @param ChatChannel $channel The channel
     */
    public function wasCreatedByImport(ChatChannel $channel): bool
    {
        return $this->createQueryBuilder('ic')
            ->select('ic.id')
            ->where('ic.channel = :channel AND (ic.target IS NULL OR ic.target = :created)')
            ->setParameter('channel', $channel)
            ->setParameter('created', ChatImportChannel::TARGET_CREATED)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }
}
