<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;

use function array_values;

/**
 * 2.43: the rows and undeletable marks of the channel list being built (ChatOwnedChannels::withUndeletableScope()).
 * The marks are read lazily, at most once per scope: the first question for one of its rows resolves them all. Call
 * scoped: set before the list is built and put back in a `finally` when it is done, so nothing outlives the call — a
 * FrankenPHP worker without a kernel reset never carries a row or a mark to the next request, and no ResetInterface
 * is needed.
 *
 * @internal
 */
final class ChatChannelUndeletableScope
{
    /** @var array<string, ChannelRow>|null channel uuid => row, while a list is built */
    private ?array $rows = null;

    /** @var array<string, bool>|null channel uuid => undeletable, once resolved */
    private ?array $marks = null;

    /**
     * Whether the current list holds the channel (false outside a list).
     *
     * @param string $channelUuid The channel's public uuid
     */
    public function holds(string $channelUuid): bool
    {
        return isset($this->rows[$channelUuid]);
    }

    /**
     * The rows of the current list (empty outside a list).
     *
     * @return list<ChannelRow>
     */
    public function rows(): array
    {
        return array_values($this->rows ?? []);
    }

    /**
     * The marks of the current list; null while not resolved yet (or outside a list).
     *
     * @return array<string, bool>|null
     */
    public function marks(): ?array
    {
        return $this->marks;
    }

    /**
     * Keeps the marks of the current list for the rest of the scope and answers them.
     *
     * @param array<string, bool> $marks channel uuid => undeletable
     *
     * @return array<string, bool>
     */
    public function resolve(array $marks): array
    {
        // @igor-ignore - Call-scoped marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->marks = $marks;

        return $marks;
    }

    /**
     * Starts a list with these rows (marks not resolved) and answers the previous state (put it back with restore()).
     *
     * @param list<ChannelRow> $rows The channels of the list
     *
     * @return array{array<string, ChannelRow>|null, array<string, bool>|null}
     */
    public function enter(array $rows): array
    {
        $previous = [$this->rows, $this->marks];
        $byUuid   = [];
        foreach ($rows as $row) {
            $byUuid[$row->getUuid()] = $row;
        }
        // @igor-ignore - Call-scoped rows of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->rows = $byUuid;
        // @igor-ignore - Call-scoped marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->marks = null;

        return $previous;
    }

    /**
     * Puts back the state enter() answered.
     *
     * @param array{array<string, ChannelRow>|null, array<string, bool>|null} $previous What enter() answered
     */
    public function restore(array $previous): void
    {
        // @igor-ignore - Call-scoped rows and marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        [$this->rows, $this->marks] = $previous;
    }
}
