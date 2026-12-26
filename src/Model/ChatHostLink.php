<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function mb_strlen;
use function preg_match;
use function strlen;
use function trim;

/**
 * 2.46: a link of the host shown in the dock's *Channel settings* (Beacon: "Previous histories"), given by a
 * ChatChannelSettingsLinksInterface. Plain values, validated here: an instance is always safe to send to the dock.
 *
 * - `label`: plain text the host already translated (1 to LABEL_MAX characters after trimming; no control, line /
 *   paragraph separator or bidirectional characters). The dock writes it with `textContent`, never as HTML.
 * - `url`: a same-origin path: exactly one leading `/`, then printable ASCII only (percent-encode the rest), never
 *   `//host`, a backslash, a scheme, whitespace or a control character; at most URL_MAX bytes.
 * - `icon`: a dock / UiKit icon key (ICON_PATTERN), drawn with the dock's icon helper (`icons` map with
 *   `icon_set: ux_icon`, or the built-in set; an unknown key shows the `link` icon).
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3).
 */
final readonly class ChatHostLink
{
    /** Longest label (characters). */
    public const int LABEL_MAX = 80;

    /** Longest URL (bytes). */
    public const int URL_MAX = 2048;

    /** An icon key. */
    public const string ICON_PATTERN = '/\A[a-z0-9-]{1,64}\z/';

    /** A root-relative path: one `/` (not followed by `/` or `\`), then printable ASCII without the backslash. */
    private const string URL_PATTERN = '~\A/(?![/\\\\])[\x21-\x5B\x5D-\x7E]*\z~';

    /** Control, format (bidirectional marks), line / paragraph separator characters. */
    private const string UNSAFE_TEXT = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    public string $label;

    /**
     * @param string $label Translated label (plain text)
     * @param string $url Same-origin path of the host page
     * @param string $icon Icon key (ICON_PATTERN)
     *
     * @throws InvalidArgumentException When the label, the URL or the icon is not valid
     */
    public function __construct(string $label, public string $url, public string $icon)
    {
        $label = trim($label);
        // preg_match() answers false on invalid UTF-8: refused like an unsafe character.
        if ($label === '' || preg_match(self::UNSAFE_TEXT, $label) !== 0 || mb_strlen($label, 'UTF-8') > self::LABEL_MAX) {
            throw new InvalidArgumentException('A host link needs a plain-text label of 1 to ' . self::LABEL_MAX . ' characters.');
        }
        if (!self::isSafeUrl($url)) {
            throw new InvalidArgumentException('A host link URL must be a same-origin path (one leading "/", printable ASCII, no "//", backslash, scheme, space or control character).');
        }
        if (preg_match(self::ICON_PATTERN, $icon) !== 1) {
            throw new InvalidArgumentException('A host link icon must match ' . self::ICON_PATTERN . '.');
        }
        $this->label = $label;
    }

    /**
     * Whether a URL is accepted as a host link URL.
     */
    public static function isSafeUrl(string $url): bool
    {
        return strlen($url) <= self::URL_MAX && preg_match(self::URL_PATTERN, $url) === 1;
    }

    /**
     * The JSON shape of the dock.
     *
     * @return array{label: string, url: string, icon: string}
     */
    public function toArray(): array
    {
        return ['label' => $this->label, 'url' => $this->url, 'icon' => $this->icon];
    }
}
