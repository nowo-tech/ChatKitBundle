<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.25 (spec 011): the host's lookup of imported guest authors (people of the source system without an account).
 * Export and erasure: ChatPersonalData::exportGuest() / eraseGuest().
 */
interface ChatGuestAuthorsInterface
{
    /**
     * The uuid of the guest of a source id in a scope; null when none (or erased: its source id is gone).
     */
    public function find(string $scopeKey, string $source, string $externalId): ?string;
}
