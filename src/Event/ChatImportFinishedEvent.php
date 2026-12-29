<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

/**
 * 2.25 (spec 011): an import run was finished (after the commit). Audit only: ids and counts. 2.50: also when the sweep
 * finished it (`swept`, the channels it discarded and why).
 */
final readonly class ChatImportFinishedEvent
{
    /**
     * @param string $runUuid The run
     * @param string $scopeKey The scope
     * @param string $source The source system
     * @param string|null $actorRef The reference of who began the run; null for a console job
     * @param int $channels Channels sealed in the run
     * @param array<string, int> $counts Totals of the run
     * @param bool $swept 2.50 (CK-IMPORT-SWEEP): finished by `nowo:chat:import:sweep` (abandoned, or its actor lost the right)
     * @param int $discarded 2.50: unsealed channels the sweep discarded
     * @param string|null $reason 2.50: why it was swept (`actor_forbidden` | `abandoned`); null when not swept
     */
    public function __construct(
        public string $runUuid,
        public string $scopeKey,
        public string $source,
        public ?string $actorRef,
        public int $channels,
        public array $counts,
        public bool $swept = false,
        public int $discarded = 0,
        public ?string $reason = null,
    ) {
    }
}
