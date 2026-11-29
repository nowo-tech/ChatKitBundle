<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Unfurl;

use Nowo\ChatKitBundle\Model\ChatLinkUnfurl;

use function mb_substr;
use function preg_match;
use function preg_replace;
use function strlen;
use function trim;

/**
 * 2.12 (spec 008): what ChatKit keeps of a host's Open Graph answer. Plain text only (control and format characters
 * removed, white space collapsed, cut to length; clients still render it as text), and the image only as a root-relative
 * URL of the host (`/…`, never `//…`, no backslash, no white space): anything else is dropped, so a reader's browser never
 * loads a third-party image. Pure functions.
 */
final class ChatUnfurlText
{
    public const int TITLE_MAX       = 200;
    public const int DESCRIPTION_MAX = 300;
    public const int SITE_MAX        = 80;
    public const int URL_MAX         = 2048;

    /**
     * The card to store, or null for "no card" (an empty title).
     *
     * @return array{title: string, description: string|null, site_name: string|null, image_url: string|null, image_width: int|null, image_height: int|null}|null
     */
    public static function card(ChatLinkUnfurl $unfurl): ?array
    {
        $title = self::text($unfurl->title, self::TITLE_MAX);
        if ($title === '') {
            return null;
        }
        $image       = self::image($unfurl->imageUrl);
        $description = self::text($unfurl->description, self::DESCRIPTION_MAX);
        $site        = self::text($unfurl->siteName, self::SITE_MAX);

        return [
            'title'        => $title,
            'description'  => $description === '' ? null : $description,
            'site_name'    => $site === '' ? null : $site,
            'image_url'    => $image,
            'image_width'  => $image === null ? null : self::dimension($unfurl->imageWidth),
            'image_height' => $image === null ? null : self::dimension($unfurl->imageHeight),
        ];
    }

    /** Plain text: no control or format characters, single spaces, at most `$max` characters. */
    public static function text(string $text, int $max): string
    {
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return trim(mb_substr($text, 0, $max));
    }

    /** A root-relative URL of the host, or null. */
    public static function image(?string $url): ?string
    {
        if ($url === null || strlen($url) > self::URL_MAX || preg_match('~^/(?![/\\\\])[^\s\\\\"\'<>`]*\z~', $url) !== 1) {
            return null;
        }

        return $url;
    }

    private static function dimension(?int $value): ?int
    {
        return $value !== null && $value >= 1 && $value <= 4096 ? $value : null;
    }
}
