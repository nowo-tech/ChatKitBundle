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
}
