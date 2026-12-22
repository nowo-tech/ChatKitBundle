<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\LinkPreview;

use function preg_match;
use function strlen;

/**
 * 2.35: the one rule for the URLs ChatKit passes to the host's ChatLinkPreviewProviderInterface, shared by the dock's
 * `GET /api/link-previews` and the client API's `GET link-previews`: at most 500 bytes of valid UTF-8, `http(s)://`
 * or a root-relative path (not `//host` and not `/\host`, which browsers read as another host), no control characters.
 */
final class ChatLinkPreviewUrls
{
    /** Distinct URLs of one previews request (the dock's batch). */
    public const int MAX_PER_REQUEST = 10;

    /** Longest URL passed to the provider (bytes). */
    public const int MAX_LENGTH = 500;

    /**
     * Whether the URL may be passed to the host's provider.
     *
     * @param string $url The URL as given
     */
    public static function accepts(string $url): bool
    {
        return $url !== ''
            && strlen($url) <= self::MAX_LENGTH
            && preg_match('//u', $url) === 1
            && preg_match('~^(/(?![/\\\\])|https?://)~i', $url) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $url) !== 1;
    }
}
