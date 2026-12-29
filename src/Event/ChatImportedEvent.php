<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

/**
 * 2.25 (spec 011): a channel's import was sealed (after the commit). Audit only: ids and counts, never names, texts or
 * external ids.
 */
final readonly class ChatImportedEvent
{
    /**
     * @param string $runUuid The run
     * @param string $scopeKey The scope
     * @param string $source The source system
     * @param string $channelUuid The channel
     * @param string $conversationUuid Its conversation
     * @param string|null $actorRef The reference of who began the run; null for a console job
     * @param array<string, int> $counts The channel's counts in the run
     * @param string $nativeMode 2.45: `refuse`, `merge` or `replace`
     * @param bool $held 2.48: whether the conversation is hidden from everyone (an imported direct conversation created
     *                   `held`, or hidden by the host)
     */
    public function __construct(
        public string $runUuid,
        public string $scopeKey,
        public string $source,
        public string $channelUuid,
        public string $conversationUuid,
        public ?string $actorRef,
        public array $counts,
        public string $nativeMode = 'refuse',
        public bool $held = false,
    ) {
    }
}
