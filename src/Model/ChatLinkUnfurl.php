<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.12 (spec 008): the Open Graph card of an external link, as the host's fetcher answers it. Plain text only (ChatKit
 * escapes and cuts it: title 200, description 300, site name 80 characters). `imageUrl` must be root-relative (`/…`,
 * served by the host's image proxy or as a signed URL); any other value is dropped.
 */
final readonly class ChatLinkUnfurl
{
    /**
     * @param string $title `og:title` (or the page title); an empty title means no card
     * @param string $description `og:description`
     * @param string $siteName `og:site_name`
     * @param string|null $imageUrl Root-relative URL of the proxied image
     * @param int|null $imageWidth Image width (1–4096) or null
     * @param int|null $imageHeight Image height (1–4096) or null
     */
    public function __construct(
        public string $title,
        public string $description = '',
        public string $siteName = '',
        public ?string $imageUrl = null,
        public ?int $imageWidth = null,
        public ?int $imageHeight = null,
    ) {
    }
}
