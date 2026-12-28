<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.47: where a discard of an imported direct conversation stands (ChatImportedDirectChannelsInterface::discard()).
 */
final readonly class ChatImportedDirectDiscardResult
{
    /** Part of it is still there: call discard() again (the trash purge also finishes it). */
    public const string DISCARDING = 'discarding';

    /** This call deleted its last rows. */
    public const string DISCARDED = 'discarded';

    /** Nothing is left of it (discarded by an earlier call, or never there). */
    public const string GONE = 'gone';

    /**
     * @param string $channelUuid The channel's public uuid
     * @param string $state `discarding`, `discarded` or `gone`
     * @param int $messages The messages this call deleted
     */
    public function __construct(
        public string $channelUuid,
        public string $state,
        public int $messages = 0,
    ) {
    }

    /**
     * Whether nothing is left of it.
     */
    public function isDone(): bool
    {
        return $this->state !== self::DISCARDING;
    }
}
