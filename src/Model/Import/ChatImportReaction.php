<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): one emoji on an imported message: the mapped people who reacted, and how many source people did
 * not map (dropped and counted, Q-I-8).
 */
final readonly class ChatImportReaction
{
    /**
     * @param string $emoji A Unicode emoji (one of the accepted reactions; others are dropped)
     * @param list<ChatUserInterface> $users The mapped reactors
     * @param int $unmappedCount Reactors who are guests or unknown (dropped)
     */
    public function __construct(
        public string $emoji,
        public array $users = [],
        public int $unmappedCount = 0,
    ) {
    }
}
