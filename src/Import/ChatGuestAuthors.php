<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use Nowo\ChatKitBundle\Contract\ChatGuestAuthorsInterface;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;

/**
 * 2.25 (spec 011): finds a guest author by its source id (one query, nothing remembered).
 */
final readonly class ChatGuestAuthors implements ChatGuestAuthorsInterface
{
    /**
     * @param ChatGuestAuthorRepository $guests The guest authors
     */
    public function __construct(private ChatGuestAuthorRepository $guests)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $scopeKey, string $source, string $externalId): ?string
    {
        if (!ChatImportRules::isExternalId($externalId)) {
            return null;
        }

        return ($this->guests->findByExternalIds($scopeKey, $source, [$externalId])[$externalId] ?? null)?->getUuid();
    }
}
