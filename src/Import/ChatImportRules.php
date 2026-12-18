<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;

use function mb_strlen;
use function mb_strrpos;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rtrim;
use function strlen;
use function trim;

/**
 * 2.25 (spec 011): the format rules of the import values (pure functions, stateless).
 *
 * - An external id or key is 1–191 bytes of valid UTF-8, with no whitespace or separator at either end and no control,
 *   format, surrogate, private-use, line or paragraph separator character anywhere (the channel key rule, longer).
 *   It is compared byte for byte.
 * - A source is a lower-case slug of 2–32 characters (`other_chat`).
 * - A display name is plain text: control, format and bidi characters become U+FFFD, then it is trimmed and cut to 80.
 * - A body over ChatMessage::MAX_LENGTH is cut at a word boundary with {@see self::SHORTENED} (Q-I-11).
 */
final class ChatImportRules
{
    /** Longest external id, in bytes (the column length). */
    public const int EXTERNAL_ID_MAX_LENGTH = 191;

    /** `source`: a lower-case letter, then 1–31 lower-case letters, digits or `_`. */
    public const string SOURCE_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

    /** The marker of a body cut on import. */
    public const string SHORTENED = '… (shortened on import)';

    /** The earliest time accepted (a message, an edit, a channel's creation). */
    public const string EARLIEST = '2000-01-01T00:00:00+00:00';

    /** How far after now a time may be (clock skew). */
    public const string FUTURE_MARGIN = '+5 minutes';

    private const string FORBIDDEN = '/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Zl}\p{Zp}]/u';

    private const string PADDED = '/\A[\s\p{Z}]|[\s\p{Z}]\z/u';

    /**
     * Whether an external id or key follows the rule.
     *
     * @param string $id The value
     * @param int $max Longest value in bytes
     */
    public static function isExternalId(string $id, int $max = self::EXTERNAL_ID_MAX_LENGTH): bool
    {
        return $id !== '' && strlen($id) <= $max && preg_match('//u', $id) === 1
            && preg_match(self::FORBIDDEN, $id) !== 1 && preg_match(self::PADDED, $id) !== 1;
    }

    /**
     * Whether a source time is accepted: from {@see self::EARLIEST} to now plus {@see self::FUTURE_MARGIN}.
     *
     * @param DateTimeImmutable $at The time
     * @param DateTimeImmutable $now The clock's now
     */
    public static function inTimeRange(DateTimeImmutable $at, DateTimeImmutable $now): bool
    {
        return $at >= new DateTimeImmutable(self::EARLIEST) && $at <= $now->modify(self::FUTURE_MARGIN);
    }

    /**
     * Whether a source follows the slug rule.
     *
     * @param string $source The value
     */
    public static function isSource(string $source): bool
    {
        return preg_match(self::SOURCE_PATTERN, $source) === 1;
    }

    /**
     * The display name to store: control, format and bidi characters replaced by U+FFFD, trimmed, cut to 80; null when
     * nothing is left.
     *
     * @param string $name The source's name
     */
    public static function displayName(string $name): ?string
    {
        if (preg_match('//u', $name) !== 1) {
            return null;
        }
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Zl}\p{Zp}]/u', "\u{FFFD}", $name));
        $name = rtrim(mb_substr($name, 0, ChatGuestAuthor::NAME_MAX_LENGTH));

        return $name === '' ? null : $name;
    }

    /**
     * Plain text of at most `$max` characters (control and bidi characters dropped, trimmed); null when empty.
     *
     * @param string|null $text The text
     * @param int $max Longest result in characters
     */
    public static function plain(?string $text, int $max): ?string
    {
        if ($text === null || preg_match('//u', $text) !== 1) {
            return null;
        }
        $text = trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $text));
        $text = rtrim(mb_substr($text, 0, $max));

        return $text === '' ? null : $text;
    }

    /**
     * The body cut below ChatMessage::MAX_LENGTH at a word boundary, with the marker; unchanged when short enough.
     *
     * @param string $body The Markdown
     *
     * @return array{string, bool} The body and whether it was cut
     */
    public static function shorten(string $body): array
    {
        if (mb_strlen($body) <= ChatMessage::MAX_LENGTH) {
            return [$body, false];
        }
        $room  = ChatMessage::MAX_LENGTH - mb_strlen(self::SHORTENED);
        $cut   = mb_substr($body, 0, $room);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $room / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        return [rtrim($cut) . self::SHORTENED, true];
    }
}
