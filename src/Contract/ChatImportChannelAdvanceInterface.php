<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;

/**
 * 2.45 (D7, Q-MG-20): the resumable steps of a `merge` or `replace` import (ChatImportChannel `nativeMode`). Kept apart
 * from ChatImportInterface so a host that implements or decorates that interface keeps working; the bundle's import facade
 * implements both (alias `Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface`).
 *
 * A `merge` seal moves the staged history into the channel in bounded steps (`phase: merging`, view state `sealing`);
 * a `replace` first moves the channel's history into its trashed snapshot (`phase: clearing`) and, on a discard, moves
 * it back (`phase: restoring`). Each step is one short unit of work under the run's lease, idempotent and checkpointed,
 * so a killed worker's step is redone by the next call.
 */
interface ChatImportChannelAdvanceInterface
{
    /**
     * Runs the next steps of the channel's pending phase for at most `import.step_budget_ms`, then returns the view with
     * `phase` and `remaining`. A no-op on a channel with nothing pending. Hosts call it until `phase` is `importing`
     * (after a clear), `sealed` (after a merge) or `discarded` (after a restore).
     *
     * @param string $runUuid The run
     * @param string $channelKey The ChatKit channel key (or the external key)
     *
     * @throws ChatImportException `run_busy`, `channel_not_found`, `replace_forbidden` (the host's port refused on the
     *                             first clearing step), `conflict`
     */
    public function advanceChannel(string $runUuid, string $channelKey): ChatImportChannelView;
}
