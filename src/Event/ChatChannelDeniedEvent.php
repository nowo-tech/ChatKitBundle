<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.19 (spec 010): a channel action refused for a reason that matters for security (`manage_forbidden` on a channel
 * the actor can see, `create_forbidden`, a look-alike name), so the host can rate-alert. Ids only. The client API also
 * dispatches its ChatClientApiDeniedEvent.
 */
final class ChatChannelDeniedEvent extends Event implements ChatImmediateEventInterface
{
    /**
     * @param string $error The error code
     * @param string|null $actorRef The actor's user reference
     * @param string|null $channelUuid The channel, when there is one
     * @param string|null $scopeKey The scope, when known
     * @param ChatChannelOrigin $origin Where the action came from
     */
    public function __construct(
        public readonly string $error,
        public readonly ?string $actorRef,
        public readonly ?string $channelUuid,
        public readonly ?string $scopeKey,
        public readonly ChatChannelOrigin $origin,
    ) {
    }
}
