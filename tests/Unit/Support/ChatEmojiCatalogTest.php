<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Support;

use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_merge;
use function count;
use function dechex;
use function file_get_contents;
use function mb_ord;
use function preg_match;
use function preg_match_all;
use function strtoupper;

/**
 * 1.35: the server's picker catalog is the dock picker's set (emoji.ts), so "More…" never offers an emoji the server
 * would refuse, nor accepts one the picker does not offer.
 */
final class ChatEmojiCatalogTest extends TestCase
{
    public function testTheCatalogIsThePickerSet(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../src/Resources/assets/src/emoji.ts');
        self::assertSame(1, preg_match('/const CATEGORIES[^=]*=\s*\[(.*?)\n\];/s', $source, $block));
        preg_match_all("/\\[\\s*'emoji_\\w+',\\s*\\[(.*?)\\]\\s*\\]/s", $block[1], $categories);
        $picker = [];
        foreach ($categories[1] as $list) {
            preg_match_all("/'([^']+)'/u", $list, $emojis);
            $picker = array_merge($picker, $emojis[1]);
        }
        self::assertSame($picker, ChatEmojiCatalog::ALL);
    }

    public function testAccepted(): void
    {
        self::assertTrue(ChatEmojiCatalog::contains('🚀'));
        self::assertFalse(ChatEmojiCatalog::contains("\u{200B}"));
        self::assertSame(['🦄'], ChatEmojiCatalog::accepted(['🦄'], false));
        $accepted = ChatEmojiCatalog::accepted(['🦄', '👍'], true);
        self::assertSame(['🦄', '👍'], [$accepted[0], $accepted[1]]);
        self::assertCount(1 + count(ChatEmojiCatalog::ALL), $accepted, 'no duplicate');
    }

    /**
     * 2.50 (CK-REACTION-TONES): the picker's toneable list is the catalogue's modifier bases, in the same order.
     */
    public function testTheToneableListIsThePickers(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../src/Resources/assets/src/emoji.ts');
        self::assertSame(1, preg_match('/export const TONEABLE[^=]*=\s*\[(.*?)\];/s', $source, $block));
        preg_match_all("/'([^']+)'/u", $block[1], $emojis);
        self::assertSame($emojis[1], ChatEmojiCatalog::toneable());
        self::assertSame(1, preg_match('/export const SKIN_TONES[^=]*=\s*\[(.*?)\];/s', $source, $tones));
        preg_match_all("/'\\\\u\{([0-9A-F]+)\}'/", $tones[1], $codes);
        self::assertSame(array_map(static fn (string $tone): string => strtoupper(dechex(mb_ord($tone))), ChatEmojiCatalog::SKIN_TONES), $codes[1]);
    }

    public function testEachModifierAfterAModifierBase(): void
    {
        foreach (ChatEmojiCatalog::SKIN_TONES as $tone) {
            self::assertTrue(ChatEmojiCatalog::isAccepted('👍' . $tone, ['👍'], true));
            self::assertFalse(ChatEmojiCatalog::isAccepted('👍' . $tone, ['👍'], false), 'off: the list only');
        }
        self::assertTrue(ChatEmojiCatalog::isAccepted('👍', ['👍'], false));
    }

    public function testRefusals(): void
    {
        $accepted = ChatEmojiCatalog::accepted(['🦄'], true);
        // A modifier after a non-modifier base, two modifiers, a lone modifier, a base not accepted, ZWJ, free strings.
        self::assertFalse(ChatEmojiCatalog::isAccepted("😀\u{1F3FB}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("🦄\u{1F3FB}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("👍\u{1F3FB}\u{1F3FB}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("👍\u{1F3FB}\u{1F3FF}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("\u{1F3FB}", $accepted, true));
        // A lone modifier a host lists is the list's (as it is), never a base for a second one.
        self::assertTrue(ChatEmojiCatalog::isAccepted("\u{1F3FB}", [...$accepted, "\u{1F3FB}"], true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("\u{1F3FB}\u{1F3FB}", [...$accepted, "\u{1F3FB}"], true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("🤚\u{1F3FB}", $accepted, true), 'a modifier base outside the list');
        self::assertFalse(ChatEmojiCatalog::isAccepted("🤷\u{1F3FB}\u{200D}\u{2642}\u{FE0F}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("🤷\u{200D}\u{1F3FB}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("x\u{1F3FB}", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("👍\u{1F3FB}\n", $accepted, true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("\xF0\x9F\x91\x8D\xF0\x9F\x8F", $accepted, true), 'invalid UTF-8');
        self::assertFalse(ChatEmojiCatalog::isAccepted("\xFF\u{1F3FB}", $accepted, true), 'invalid UTF-8 base');
    }

    public function testVs16(): void
    {
        // ✌️ is listed with VS16; the toned sequence drops it (fully qualified), and keeping it is refused.
        self::assertTrue(ChatEmojiCatalog::isAccepted("✌\u{1F3FD}", ['✌️'], true));
        self::assertFalse(ChatEmojiCatalog::isAccepted("✌\u{FE0F}\u{1F3FD}", ['✌️'], true));
        // A base listed without VS16 takes a tone too.
        self::assertTrue(ChatEmojiCatalog::isAccepted("☝\u{1F3FB}", ['☝'], true));
        self::assertTrue(ChatEmojiCatalog::isModifierBase('✌️'));
        self::assertTrue(ChatEmojiCatalog::isModifierBase('🤝'));
        self::assertFalse(ChatEmojiCatalog::isModifierBase('🫡'));
        self::assertFalse(ChatEmojiCatalog::isModifierBase(''));
        self::assertFalse(ChatEmojiCatalog::isModifierBase("\u{FE0F}"));
        self::assertFalse(ChatEmojiCatalog::isModifierBase('👍👍'));
        self::assertFalse(ChatEmojiCatalog::isModifierBase("\xFF"));
        self::assertTrue(ChatEmojiCatalog::isModifierBase("\u{1FAF8}"), 'the last range');
        self::assertFalse(ChatEmojiCatalog::isModifierBase("\u{1FAF9}"));
    }
}
