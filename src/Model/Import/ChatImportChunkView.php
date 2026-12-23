<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

/**
 * 2.25 (spec 011): what one importMessages() call stored: new rows, rows it already held (a re-run), the skipped items
 * (at most 100 listed) and the counts of the chunk.
 */
final readonly class ChatImportChunkView
{
    /** Most skipped items listed. */
    public const int MAX_LISTED = 100;

    /**
     * @param int $imported Messages written (new, or a placeholder filled)
     * @param int $duplicates Messages already held by this channel (skipped without a change)
     * @param list<array{externalId: string, reason: string}> $skipped Items not written, and why
     * @param array<string, int> $counts The chunk's counts
     * @param int $duplicatesElsewhere 2.39 (spec 024): messages already imported into another channel of the scope
     *                                 (skipped: never moved nor copied)
     */
    public function __construct(
        public int $imported,
        public int $duplicates,
        public array $skipped = [],
        public array $counts = [],
        public int $duplicatesElsewhere = 0,
    ) {
    }

    /**
     * One count (0 when none).
     *
     * @param string $key The count's name
     */
    public function count(string $key): int
    {
        return $this->counts[$key] ?? 0;
    }
}
