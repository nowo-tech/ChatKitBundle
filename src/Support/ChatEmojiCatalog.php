<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Support;

use function array_filter;
use function array_merge;
use function array_unique;
use function array_values;
use function in_array;
use function mb_ord;
use function mb_strlen;
use function preg_match;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * 1.35: the curated emoji set of the dock's picker (`emoji.ts`, same order), so the "More…" item of the message menu can
 * react with any of them (`message_menu.quick_reactions.picker`). A parity test keeps both lists equal. Nothing else is
 * accepted as a reaction: no arbitrary string, so no invisible or look-alike "emoji" is ever stored.
 *
 * Stateless (constants only).
 */
final class ChatEmojiCatalog
{
    /** Every emoji of the picker, by category (smileys, gestures, objects, symbols). */
    public const array ALL = [
        // smileys
        '😀', '😃', '😄', '😁', '😆', '😅', '😂', '🤣', '😊', '🙂', '😉', '😍', '😘', '😎', '🤩', '🤔', '🤨', '😐', '🙄', '😏', '😴', '😌', '😜', '🤪', '😬', '😮', '😯', '😲', '😳', '🥺', '😢', '😭', '😤', '😠', '😡', '🤯', '😱', '🥳', '🤗', '🤫', '🤭', '🙃', '😇', '🤓', '🧐', '😷', '🤒', '🤕', '🥵', '🥶',
        // gestures
        '👍', '👎', '👌', '✌️', '🤞', '🤝', '👏', '🙌', '👐', '🙏', '💪', '👋', '🤙', '👀', '🫡', '🤷', '🤦', '🙋', '🙆', '🙅', '💯', '❤️', '🧡', '💛', '💚', '💙', '💜', '🖤', '💔', '✨',
        // objects
        '🔥', '🚀', '🎉', '🎯', '🏆', '⚡', '💡', '🐛', '🔧', '🛠️', '⚙️', '🧪', '📦', '📈', '📉', '📊', '🗂️', '📌', '📎', '🔒', '🔑', '💻', '🖥️', '📱', '☕', '🍕', '🍺', '⏰', '📅', '📝',
        // symbols
        '✅', '❌', '⚠️', '❗', '❓', '➕', '➖', '🔁', '🔄', '⏳', '🆗', '🆕', '🔴', '🟠', '🟡', '🟢', '🔵', '🟣', '⭐', '💬',
    ];

    /**
     * 2.50 (CK-REACTION-TONES): the code points with the Unicode property Emoji_Modifier_Base (Unicode 17, emoji-data.txt),
     * as inclusive ranges. Only these take a skin tone.
     */
    public const array MODIFIER_BASES = [
        [0x261D, 0x261D], [0x26F9, 0x26F9], [0x270A, 0x270D], [0x1F385, 0x1F385], [0x1F3C2, 0x1F3C4], [0x1F3C7, 0x1F3C7],
        [0x1F3CA, 0x1F3CC], [0x1F442, 0x1F443], [0x1F446, 0x1F450], [0x1F466, 0x1F478], [0x1F47C, 0x1F47C], [0x1F481, 0x1F483],
        [0x1F485, 0x1F487], [0x1F48F, 0x1F48F], [0x1F491, 0x1F491], [0x1F4AA, 0x1F4AA], [0x1F574, 0x1F575], [0x1F57A, 0x1F57A],
        [0x1F590, 0x1F590], [0x1F595, 0x1F596], [0x1F645, 0x1F647], [0x1F64B, 0x1F64F], [0x1F6A3, 0x1F6A3], [0x1F6B4, 0x1F6B6],
        [0x1F6C0, 0x1F6C0], [0x1F6CC, 0x1F6CC], [0x1F90C, 0x1F90C], [0x1F90F, 0x1F90F], [0x1F918, 0x1F91F], [0x1F926, 0x1F926],
        [0x1F930, 0x1F939], [0x1F93C, 0x1F93E], [0x1F977, 0x1F977], [0x1F9B5, 0x1F9B6], [0x1F9B8, 0x1F9B9], [0x1F9BB, 0x1F9BB],
        [0x1F9CD, 0x1F9CF], [0x1F9D1, 0x1F9DD], [0x1FAC3, 0x1FAC5], [0x1FAF0, 0x1FAF8],
    ];

    /** 2.50: the five Fitzpatrick modifiers (U+1F3FB–U+1F3FF), lightest first. */
    public const array SKIN_TONES = ["\u{1F3FB}", "\u{1F3FC}", "\u{1F3FD}", "\u{1F3FE}", "\u{1F3FF}"];

    /** Emoji presentation selector (VS16): dropped from the base of a modifier sequence. */
    private const string VS16 = "\u{FE0F}";

    /** One Fitzpatrick modifier at the end of the string (4 bytes in UTF-8). */
    private const string TONE_SUFFIX = '/[\x{1F3FB}-\x{1F3FF}]\z/u';

    /**
     * Whether the emoji is one of the picker's.
     *
     * @param string $emoji The emoji
     *
     * @return bool True when the catalog has it
     */
    public static function contains(string $emoji): bool
    {
        return in_array($emoji, self::ALL, true);
    }

    /**
     * The reactions the server accepts: the configured ones, plus the catalog when the picker is offered.
     *
     * @param list<string> $configured `reactions`
     * @param bool $picker `message_menu.quick_reactions.picker`
     *
     * @return list<string> Every accepted emoji, configured ones first, no duplicate
     */
    public static function accepted(array $configured, bool $picker): array
    {
        return array_values(array_unique($picker ? array_merge($configured, self::ALL) : $configured));
    }

    /**
     * 2.50 (CK-REACTION-TONES): whether one emoji (a single code point, optionally followed by VS16) takes a skin tone.
     *
     * @param string $emoji The emoji, as the allow-list holds it
     *
     * @return bool True when its base has the Emoji_Modifier_Base property
     */
    public static function isModifierBase(string $emoji): bool
    {
        $base = str_ends_with($emoji, self::VS16) ? substr($emoji, 0, -strlen(self::VS16)) : $emoji;
        if ($base === '' || preg_match('//u', $base) !== 1 || mb_strlen($base, 'UTF-8') !== 1) {
            return false;
        }
        $code = mb_ord($base, 'UTF-8');
        foreach (self::MODIFIER_BASES as [$from, $to]) {
            if ($code >= $from && $code <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * 2.50: the picker's emoji that take a skin tone (emoji.ts `TONEABLE`, same order; the parity test keeps both equal).
     *
     * @return list<string>
     */
    public static function toneable(): array
    {
        return array_values(array_filter(self::ALL, self::isModifierBase(...)));
    }

    /**
     * 2.50 (CK-REACTION-TONES): whether the server accepts a reaction. It is in the allow-list as it is; or, with
     * `reaction_skin_tones`, it is exactly one accepted emoji whose base takes a modifier, without the base's VS16 (as
     * Unicode's fully-qualified modifier sequences are), followed by exactly one Fitzpatrick modifier. Byte for byte:
     * no free string, no ZWJ sequence, no second modifier.
     *
     * @param string $emoji The reaction asked for
     * @param list<string> $accepted The accepted reactions (`accepted()`)
     * @param bool $skinTones `reaction_skin_tones`
     *
     * @return bool True when it may be stored
     */
    public static function isAccepted(string $emoji, array $accepted, bool $skinTones): bool
    {
        if (in_array($emoji, $accepted, true)) {
            return true;
        }
        if (!$skinTones || preg_match(self::TONE_SUFFIX, $emoji) !== 1) {
            return false;
        }
        // The modifier is 4 bytes; the base is what precedes it, never with its VS16 (the sequence is fully qualified).
        $base = substr($emoji, 0, -4);
        if (str_ends_with($base, self::VS16) || !self::isModifierBase($base)) {
            return false;
        }

        return in_array($base, $accepted, true) || in_array($base . self::VS16, $accepted, true);
    }
}
