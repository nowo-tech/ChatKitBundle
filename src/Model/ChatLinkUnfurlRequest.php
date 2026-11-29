<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.12 (spec 008): one external link of a sent message whose Open Graph card ChatKit asks the host to fetch.
 */
final readonly class ChatLinkUnfurlRequest
{
    /**
     * @param string $url The normalized http(s) URL as written in the message (untrusted: fetch it through the outbound URL guard)
     * @param string $host Its lower-case ASCII host
     * @param string $conversationUuid The conversation
     * @param string $messageUuid The message
     * @param string|null $authorPublicId Who wrote it
     */
    public function __construct(
        public string $url,
        public string $host,
        public string $conversationUuid,
        public string $messageUuid,
        public ?string $authorPublicId,
    ) {
    }
}
