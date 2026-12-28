<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use DateTimeImmutable;

/**
 * 2.47: an imported direct conversation as the host sees it (ChatImportedDirectChannelsInterface): ids, its people and
 * its state. No content.
 */
final readonly class ChatImportedDirectChannelView
{
    /**
     * @param string $uuid The channel's public uuid
     * @param string $key The channel key
     * @param string $conversationUuid Its conversation's public uuid
     * @param string $scopeKey Its scope
     * @param string $name Its name
     * @param list<string> $memberRefs The user references of its person rules (whom to ask for consent), sorted
     * @param bool $held Whether the host hid it (from everyone, its members included)
     * @param DateTimeImmutable|null $heldAt Hidden since; null when not hidden
     * @param bool $discarding Whether a discard began (it is being deleted; never shown again)
     * @param string|null $externalKey The source key it was imported from; null when the mapping is gone
     * @param DateTimeImmutable $createdAt When it was created (the source's time for an import)
     */
    public function __construct(
        public string $uuid,
        public string $key,
        public string $conversationUuid,
        public string $scopeKey,
        public string $name,
        public array $memberRefs,
        public bool $held,
        public ?DateTimeImmutable $heldAt,
        public bool $discarding,
        public ?string $externalKey,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
