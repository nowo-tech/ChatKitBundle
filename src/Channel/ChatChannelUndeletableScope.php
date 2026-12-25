<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

/**
 * 2.43: the undeletable marks of the channel list being built (ChatOwnedChannels::withUndeletableScope()). Call
 * scoped: set before the list is built and put back in a `finally` when it is done, so nothing outlives the call — a
 * FrankenPHP worker without a kernel reset never carries a mark to the next request, and no ResetInterface is needed.
 *
 * @internal
 */
final class ChatChannelUndeletableScope
{
    /** @var array<string, bool>|null channel uuid => undeletable, while a list is built */
    private ?array $marks = null;

    /**
     * The mark of the channel in the current list; null outside a list or for a channel the list did not ask.
     *
     * @param string $channelUuid The channel's public uuid
     */
    public function markOf(string $channelUuid): ?bool
    {
        return $this->marks[$channelUuid] ?? null;
    }

    /**
     * Replaces the marks and answers the previous ones (put them back with restore()).
     *
     * @param array<string, bool> $marks channel uuid => undeletable
     *
     * @return array<string, bool>|null
     */
    public function enter(array $marks): ?array
    {
        $previous = $this->marks;
        // @igor-ignore - Call-scoped marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->marks = $marks;

        return $previous;
    }

    /**
     * Puts back the marks enter() answered (null: outside every list).
     *
     * @param array<string, bool>|null $previous What enter() answered
     */
    public function restore(?array $previous): void
    {
        // @igor-ignore - Call-scoped marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->marks = $previous;
    }
}
