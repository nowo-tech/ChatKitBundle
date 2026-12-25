<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.43: optional batch form of ChatChannelDeletePolicyInterface. Implement it on the same service (`channels.policy`)
 * so a channel list asks once for all its channels instead of once per channel: a host call of
 * ChatChannelsInterface::channelsFor() (every `permissions.delete` of it) calls undeletableUuids() at most once, with
 * the channels whose name is not one of `channels.undeletable_names`, and only when the list first needs one of them
 * (a viewer who manages nothing causes no call). Single reads (one channel, a delete) keep calling
 * isUndeletable(); both must give the same answer for a channel.
 *
 * A policy without this interface keeps the per-channel questions. Framework-free (REQ-ARCH-001 rules 1 and 3). Asked
 * on every list, never memoised beyond that one call. An exception, or an answer that is not a list of strings, marks
 * every channel asked "undeletable" (fail closed; the class is logged, never the message); uuids that were not asked
 * are ignored (answer them byte for byte as given). Detected with `instanceof` on the `channels.policy` service: a decorator or proxy of it must implement
 * and forward this interface (and ChatChannelDeletePolicyInterface).
 */
interface ChatChannelBatchDeletePolicyInterface extends ChatChannelDeletePolicyInterface
{
    /**
     * The channels of the list that may never be deleted.
     *
     * Do not call back into ChatKit from here (isUndeletable(), the channel voter, a channel list): while this call runs
     * every channel of the list answers "undeletable", so a re-entrant read sees no deletable channel.
     *
     * @param list<ChatChannelDeleteRef> $channels The channels asked (at least one)
     *
     * @return list<string> The uuids of the channels that may never be deleted, byte for byte as given in
     *                      ChatChannelDeleteRef::$channelUuid; any other string is ignored; the others may be deleted
     */
    public function undeletableUuids(array $channels): array;
}
