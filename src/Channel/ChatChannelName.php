<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Normalizer;
use Spoofchecker;

use function class_exists;
use function count;
use function mb_convert_case;
use function mb_strlen;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function strtr;
use function substr;
use function trim;

use const MB_CASE_FOLD;

/**
 * 2.19 (spec 010, Q-A-3): the name rules of ChatKit-owned channels.
 *
 * - normalise(): trimmed, a leading `#` dropped, Unicode NFC, inner whitespace runs collapsed to one space; 2–60
 *   characters; refused (never cleaned): control, format (bidi overrides, zero-width; the zero-width joiner of emoji
 *   sequences stays), surrogate, private-use, line and paragraph separator characters; names without any letter or
 *   digit (`emoji_only`); Latin mixed with Cyrillic or Greek letters (`mixed_script`, ChatKit's own script check, plus
 *   ext-intl's Spoofchecker mixed-script-confusable check when it is loaded).
 * - skeleton(): the look-alike key stored in `name_key` (unique per scope): NFKC case fold, accents stripped, Cyrillic /
 *   Greek homoglyphs folded to Latin, `0`→`o`, `1` / `l` / `|`→`i`, `rn`→`m`, every run of `-`, `_`, `.` and spaces
 *   folded to one `-`.
 *
 * Stateless.
 */
final class ChatChannelName
{
    public const int MIN_LENGTH = 2;

    public const int MAX_LENGTH = 60;

    /** Longest skeleton (the `name_key` column, bytes). */
    public const int KEY_MAX_LENGTH = 240;

    /** Refusal reasons (`details.reason` of `invalid_name`). */
    public const string LENGTH       = 'length';
    public const string CHARACTERS   = 'characters';
    public const string MIXED_SCRIPT = 'mixed_script';
    public const string EMOJI_ONLY   = 'emoji_only';

    /** Control, format (but the zero-width joiner), surrogate, private-use, line and paragraph separators. */
    private const string FORBIDDEN = '/[\p{Cc}\p{Cs}\p{Co}\p{Zl}\p{Zp}]|(?!\x{200D})\p{Cf}/u';

    /** Cyrillic and Greek letters that read as Latin ones (lower case, after the case fold). */
    private const array CONFUSABLES = [
        // Cyrillic
        'а' => 'a', 'в' => 'b', 'г' => 'r', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'з' => '3', 'и' => 'u', 'й' => 'u', 'к' => 'k',
        'м' => 'm', 'н' => 'h', 'о' => 'o', 'п' => 'n', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x', 'ц' => 'u',
        'ш' => 'w', 'щ' => 'w', 'ь' => 'b', 'ѕ' => 's', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'ԁ' => 'd', 'ӏ' => 'i', 'ԛ' => 'q',
        'ԝ' => 'w', 'һ' => 'h', 'ү' => 'y', 'ө' => 'o', 'ӧ' => 'o',
        // Greek
        'α' => 'a', 'β' => 'b', 'γ' => 'y', 'ε' => 'e', 'ζ' => 'z', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'μ' => 'u', 'ν' => 'v',
        'ο' => 'o', 'ρ' => 'p', 'σ' => 'o', 'ς' => 'c', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ω' => 'w', 'ϲ' => 'c', 'ϳ' => 'j',
        // Digits and look-alike Latin
        '0' => 'o', '1' => 'i', 'l' => 'i', '|' => 'i', 'ı' => 'i',
    ];

    /**
     * The name as stored, or the refusal reason.
     *
     * @param string $name What the person typed
     *
     * @return array{name: string|null, reason: string|null} Exactly one of the two is set
     */
    public static function normalise(string $name): array
    {
        if (preg_match('//u', $name) !== 1) {
            return ['name' => null, 'reason' => self::CHARACTERS];
        }
        $name = trim($name);
        if (str_starts_with($name, '#')) {
            $name = trim(substr($name, 1));
        }
        // Valid UTF-8 (checked above) always normalises; without ext-intl or the polyfill the name stays as typed.
        $name = class_exists(Normalizer::class) ? (string) Normalizer::normalize($name, Normalizer::FORM_C) : $name;
        if (preg_match(self::FORBIDDEN, $name) === 1) {
            return ['name' => null, 'reason' => self::CHARACTERS];
        }
        $name   = (string) preg_replace('/[\s\p{Zs}]+/u', ' ', $name);
        $length = mb_strlen($name);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            return ['name' => null, 'reason' => self::LENGTH];
        }
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1) {
            return ['name' => null, 'reason' => self::EMOJI_ONLY];
        }
        if (self::mixesScripts($name)) {
            return ['name' => null, 'reason' => self::MIXED_SCRIPT];
        }

        return ['name' => $name, 'reason' => null];
    }

    /**
     * The look-alike skeleton of a normalised name (`name_key`).
     *
     * @param string $name A name normalise() accepted
     * @param bool $cut Whether to cut it to the key length (false: the whole text, for a description search, audit
     *                  ZMH-I3)
     */
    public static function skeleton(string $name, bool $cut = true): string
    {
        $intl = class_exists(Normalizer::class);
        $name = mb_convert_case($intl ? (string) Normalizer::normalize($name, Normalizer::FORM_KC) : $name, MB_CASE_FOLD, 'UTF-8');
        $name = $intl ? (string) preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($name, Normalizer::FORM_D)) : $name;
        $name = strtr($name, self::CONFUSABLES);
        $name = strtr($name, ['rn' => 'm', 'vv' => 'w']);
        $name = trim((string) preg_replace('/[\s\p{Zs}._-]+/u', '-', $name), '-');

        return $cut ? substr($name, 0, self::KEY_MAX_LENGTH) : $name;
    }

    /**
     * Whether the name mixes Latin with Cyrillic or Greek letters (script-neutral: digits, `-`, `_`, `.`, spaces,
     * symbols and emoji).
     */
    private static function mixesScripts(string $name): bool
    {
        $scripts = [];
        foreach (['latin' => '/\p{Latin}/u', 'cyrillic' => '/\p{Cyrillic}/u', 'greek' => '/\p{Greek}/u'] as $script => $pattern) {
            if (preg_match($pattern, $name) === 1) {
                $scripts[$script] = true;
            }
        }

        return count($scripts) > 1 || (class_exists(Spoofchecker::class) && self::confusable($name));
    }

    /**
     * ext-intl's mixed-script-confusable check (a whole-script look-alike that the table above does not name).
     */
    private static function confusable(string $name): bool
    {
        $checker = new Spoofchecker();
        $checker->setChecks(Spoofchecker::MIXED_SCRIPT_CONFUSABLE);

        return $checker->isSuspicious($name);
    }
}
