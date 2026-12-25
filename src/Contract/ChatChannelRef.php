<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.43: one channel of a list asked to ChatChannelBatchDeletePolicyInterface::undeletableUuids() — the same three
 * values as ChatChannelDeletePolicyInterface::isUndeletable() takes.
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3): plain strings only. Not to be confused with
 * `Nowo\ChatKitBundle\Model\ChatChannelRef`, the sidebar entry of ChatChannelsInterface::channelRefsFor().
 */
final readonly class ChatChannelRef
{
    /**
     * @param string $scopeKey The channel's scope
     * @param string $channelKey The channel's conversation key (`channels.key_prefix` + uuid, or the key it was imported with)
     * @param string $channelUuid The channel's public uuid
     */
    public function __construct(
        public string $scopeKey,
        public string $channelKey,
        public string $channelUuid,
    ) {
    }
}
