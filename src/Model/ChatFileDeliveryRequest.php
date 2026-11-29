<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.12 (spec 008): how ChatKit wants one checked download delivered by its storage.
 */
final readonly class ChatFileDeliveryRequest
{
    /**
     * @param string|null $range The request's `Range` header (null when absent or when `If-Range` is present)
     * @param bool $inline Audio and video (the browser's player); everything else is a download
     * @param int $ttlSeconds Longest lifetime of a pre-signed storage URL behind a redirect (`download.storage_ttl_seconds`)
     * @param string $name Sanitized file name (for the storage's own `Content-Disposition`, if it sets one)
     * @param string $mediaType The allow-listed media type the bytes are served with
     * @param int $size Bytes
     */
    public function __construct(
        public ?string $range,
        public bool $inline,
        public int $ttlSeconds,
        public string $name,
        public string $mediaType,
        public int $size,
    ) {
    }
}
