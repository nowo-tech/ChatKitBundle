<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

/**
 * 2.25 (spec 011): an import run was finished (after the commit). Audit only: ids and counts.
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
     */
    public function __construct(
        public string $runUuid,
        public string $scopeKey,
        public string $source,
        public ?string $actorRef,
        public int $channels,
        public array $counts,
    ) {
    }
}
