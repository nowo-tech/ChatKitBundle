<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

/**
 * 2.25 (spec 011): a guest author was erased (after the commit). Ids only: a host search index re-indexes the messages.
 */
final readonly class ChatGuestErasedEvent
{
    /**
     * @param string $guestUuid The guest
     * @param list<int> $messageIds The messages that became tombstones
     */
    public function __construct(
        public string $guestUuid,
        public array $messageIds,
    ) {
    }
}
