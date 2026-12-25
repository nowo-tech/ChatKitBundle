<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Closure;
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

    /** Audit L-1: true while the batch call of a list runs (nested lists keep it). */
    private bool $resolving = false;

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
     * Whether the marks are being resolved (the batch call is running). A row held then answers "undeletable" without a
     * port call, so a policy that calls back into ChatKit never recurses (audit L-1).
     */
    public function resolving(): bool
    {
        return $this->resolving;
    }

    /**
     * Resolves the marks of the current list with `$compute` (the one batch call), keeps them for the rest of the scope
     * and answers them. resolving() is true while `$compute` runs and is put back in a `finally`.
     *
     * @param Closure(): array<string, bool> $compute channel uuid => undeletable
     *
     * @return array<string, bool>
     */
    public function resolveWith(Closure $compute): array
    {
        $was = $this->resolving;
        // @igor-ignore - Call-scoped flag of one channel list, put back in a finally right below.
        $this->resolving = true;
        try {
            $marks = $compute();
        } finally {
            // @igor-ignore - Call-scoped flag of one channel list, put back in this finally.
            $this->resolving = $was;
        }
        // @igor-ignore - Call-scoped marks of one channel list, put back in a finally by ChatOwnedChannels::withUndeletableScope().
        $this->marks = $marks;

        return $marks;
    }

    /**
     * Starts a list with these rows (marks not resolved) and answers the previous state (put it back with restore()).
     * A list started while a batch call runs keeps resolving() true: its rows answer "undeletable" without the port.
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
