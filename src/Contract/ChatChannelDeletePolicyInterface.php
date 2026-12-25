<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.40 (spec 025, D9): optional companion of ChatChannelPolicyInterface. Implement it on the same service
 * (`channels.policy`) to mark ChatKit-owned channels that may never be deleted — a scope's default or general
 * channel, a project's alert channel. Without this interface only the names of `channels.undeletable_names` are
 * protected.
 *
 * A marked channel answers `409 channel_undeletable` to a delete, and its settings show no *Delete channel* action
 * (`permissions.delete: false`). Archiving and every other change stay as they are.
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3). Asked on every request, never memoised across requests. An exception
 * answers "undeletable" (fail closed; the class is logged, never the message). Detected with `instanceof` on the
 * `channels.policy` service: a decorator or proxy of it must implement and forward this interface.
 *
 * 2.43: implement ChatChannelBatchDeletePolicyInterface instead to answer a channel list in one call.
 */
interface ChatChannelDeletePolicyInterface
{
    /**
     * Whether the channel may never be deleted.
     *
     * @param string $scopeKey The channel's scope
     * @param string $channelKey The channel's conversation key (`channels.key_prefix` + uuid, or the key it was imported with)
     * @param string $channelUuid The channel's public uuid
     */
    public function isUndeletable(string $scopeKey, string $channelKey, string $channelUuid): bool;
}
