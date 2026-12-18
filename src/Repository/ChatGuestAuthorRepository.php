<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;

use function array_chunk;
use function array_keys;
use function array_values;

/**
 * 2.25 (spec 011): guest authors. Every lookup is re-checked byte for byte in PHP (house rule LQ).
 *
 * @extends ServiceEntityRepository<ChatGuestAuthor>
 */
class ChatGuestAuthorRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatGuestAuthor::class);
    }

    /**
     * The guests of some external ids in a scope and source (one query per 500 ids; none for an empty list).
     *
     * @param string $scopeKey The scope
     * @param string $source The source
     * @param list<string> $externalIds The external ids
     *
     * @return array<string, ChatGuestAuthor> externalId => guest
     */
    public function findByExternalIds(string $scopeKey, string $source, array $externalIds): array
    {
        $wanted = [];
        foreach ($externalIds as $id) {
            $wanted[$id] = true;
        }
        $found = [];
        foreach (array_chunk(array_keys($wanted), ChatImportRefRepository::BATCH) as $ids) {
            /** @var list<ChatGuestAuthor> $rows */
            $rows = $this->createQueryBuilder('g')
                ->where('g.scopeKey = :scope AND g.source = :source AND g.externalId IN (:ids)')
                ->setParameter('scope', $scopeKey)
                ->setParameter('source', $source)
                ->setParameter('ids', array_values($ids), ArrayParameterType::STRING)
                ->getQuery()
                ->getResult();
            foreach ($rows as $guest) {
                if ($guest->getScopeKey() === $scopeKey && $guest->getSource() === $source && isset($wanted[$guest->getExternalId()])) {
                    $found[$guest->getExternalId()] = $guest;
                }
            }
        }

        return $found;
    }

    /**
     * The guest of a public id; null when none.
     *
     * @param string $uuid The guest's uuid
     */
    public function findOneByUuid(string $uuid): ?ChatGuestAuthor
    {
        $guest = $uuid === '' ? null : $this->findOneBy(['uuid' => $uuid]);

        return $guest instanceof ChatGuestAuthor && $guest->getUuid() === $uuid ? $guest : null;
    }
}
