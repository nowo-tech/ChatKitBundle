<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

/**
 * 2.25 (spec 011): a run with its channels and the totals: status() and finish().
 */
final readonly class ChatImportReport
{
    /**
     * @param string $runUuid The run's id
     * @param string $state `running` or `finished`
     * @param list<ChatImportChannelView> $channels The run's channels
     * @param array<string, int> $counts Totals of the channels
     */
    public function __construct(
        public string $runUuid,
        public string $state,
        public array $channels = [],
        public array $counts = [],
    ) {
    }

    /**
     * One total (0 when none).
     *
     * @param string $key The count's name
     */
    public function count(string $key): int
    {
        return $this->counts[$key] ?? 0;
    }
}
