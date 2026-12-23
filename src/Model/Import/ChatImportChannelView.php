<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

/**
 * 2.25 (spec 011): a channel of a run: its ChatKit key (what importMessages(), sealChannel() and discardChannel()
 * take; the external key works too), its state, its resume point and its counts.
 */
final readonly class ChatImportChannelView
{
    public const string IMPORTING = 'importing';
    public const string SEALED    = 'sealed';
    public const string DISCARDED = 'discarded';

    /** 2.39 (spec 024): the run created the channel. */
    public const string TARGET_CREATED = 'created';

    /** 2.39 (spec 024): the run imports into a channel that existed before it. */
    public const string TARGET_EXISTING = 'existing';

    /**
     * @param string $channelKey The ChatKit channel key
     * @param string $externalKey The source's channel key
     * @param string $channelUuid The channel's public id
     * @param string $conversationUuid The conversation's public id
     * @param string $name The stored name
     * @param string $state `importing`, `sealed` or `discarded`
     * @param bool $renamed Whether the stored name differs from the source's (this upsert)
     * @param string|null $lastExternalId The last message stored (the resume point)
     * @param array<string, int> $counts The counts so far (2.39: `membersAdded`, `membersSkipped` among them)
     * @param string $target 2.39: `created` (this run created the channel) or `existing` (it existed before the run)
     */
    public function __construct(
        public string $channelKey,
        public string $externalKey,
        public string $channelUuid,
        public string $conversationUuid,
        public string $name,
        public string $state,
        public bool $renamed = false,
        public ?string $lastExternalId = null,
        public array $counts = [],
        public string $target = self::TARGET_CREATED,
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
