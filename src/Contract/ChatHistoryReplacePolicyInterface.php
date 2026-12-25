<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatReplaceDecision;

/**
 * 2.45 (FR-MG-201, FR-MG-208): the host's port for a `replace` import (`import.replace_policy`, optional). Without it every
 * `replace` is refused `replace_forbidden` (deny by default).
 *
 * mayReplace() is asked on the run's first upsert of the channel and again in the first clearing step, under the
 * channel's lock (a hold placed in between wins). holdsPurge() is asked by `nowo:chat:purge` before it purges an expired
 * history snapshot of the channel.
 */
interface ChatHistoryReplacePolicyInterface
{
    /**
     * Whether the actor may move the channel's current history into a snapshot and import over it.
     *
     * @param ChatUserInterface|null $actor The run's actor; null for a console job
     * @param string $scopeKey The channel's scope
     * @param string $channelUuid The channel
     * @param string $source The run's source
     */
    public function mayReplace(?ChatUserInterface $actor, string $scopeKey, string $channelUuid, string $source): ChatReplaceDecision;

    /**
     * Whether the channel is under a hold now: its expired history snapshots are then kept by the purge (they stay
     * restorable until the hold is released and the next purge runs).
     *
     * @param string $scopeKey The channel's scope
     * @param string $channelUuid The channel (the snapshot's channel, not the snapshot)
     */
    public function holdsPurge(string $scopeKey, string $channelUuid): bool;
}
