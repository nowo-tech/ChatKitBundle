<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.19 (spec 010): the subject of ChatChannelVoter::CREATE — a host scope a channel would be created in.
 */
final readonly class ChatChannelScope
{
    /**
     * @param string $key The scope key
     */
    public function __construct(
        public string $key,
    ) {
    }
}
