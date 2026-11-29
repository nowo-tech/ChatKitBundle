<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.11: a desktop client sent its heartbeat (`POST <prefix>/chat/v1/presence/desktop`), after
 * ChatDesktopPresenceInterface::record() returned. Ids only: never the token or chat data. A host that keeps the
 * "desktop can show notifications" marker in its own store may listen to it instead of replacing the port.
 */
final class ChatDesktopPresenceEvent extends Event
{
    /**
     * @param string $tokenId The token's id (never the secret)
     * @param string $userPublicId The public id of the token's person
     * @param bool $notifications Whether the client can show chat notifications now
     * @param string|null $contextKey The context of the request; null for a host without contexts
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $userPublicId,
        public readonly bool $notifications,
        public readonly ?string $contextKey = null,
    ) {
    }
}
