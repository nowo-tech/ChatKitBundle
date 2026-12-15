<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.19 (spec 010, T003): channel names are normalised, risky ones refused, and look-alikes share one skeleton.
 */
final class ChatChannelNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null, string|null}>
     */
    public static function names(): iterable
    {
        yield 'trimmed, hash and spaces' => ['  #Design   review ', 'Design review', null];
        yield 'emoji with a word' => ['🚀 Launch', '🚀 Launch', null];
        yield 'accents' => ['Diseño', 'Diseño', null];
        yield 'all Cyrillic' => ['Дизайн', 'Дизайн', null];
        yield 'invalid UTF-8' => ["\xC3\x28", null, ChatChannelName::CHARACTERS];
        yield 'bidi override' => ["ab\u{202E}cd", null, ChatChannelName::CHARACTERS];
        yield 'zero-width space' => ["ab\u{200B}cd", null, ChatChannelName::CHARACTERS];
        yield 'control character' => ["ab\x07cd", null, ChatChannelName::CHARACTERS];
        yield 'too short' => ['a', null, ChatChannelName::LENGTH];
        yield 'too long' => [str_repeat('a', 61), null, ChatChannelName::LENGTH];
        yield 'emoji only' => ['🚀🚀', null, ChatChannelName::EMOJI_ONLY];
        yield 'Latin with a Cyrillic "a"' => ["Desig\u{043D}", null, ChatChannelName::MIXED_SCRIPT];
        yield 'Latin with Greek omicron' => ["Pr\u{03BF}ject", null, ChatChannelName::MIXED_SCRIPT];
    }

    #[DataProvider('names')]
    public function testNormalise(string $typed, ?string $name, ?string $reason): void
    {
        self::assertSame(['name' => $name, 'reason' => $reason], ChatChannelName::normalise($typed));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lookAlikes(): iterable
    {
        yield 'case' => ['Design', 'DESIGN'];
        yield 'digits for letters' => ['design', 'des1gn'];
        yield 'separators' => ['design review', 'design_review'];
        yield 'dots and dashes' => ['design-review', 'design..review'];
        yield 'accents' => ['resume', 'résumé'];
        yield 'rn for m' => ['modern', 'rnodern'];
        yield 'vv for w' => ['wiki', 'vviki'];
        yield 'width forms' => ['design', 'ｄｅｓｉｇｎ'];
        yield 'whole Cyrillic' => ['cop', 'сор'];
        yield 'l and 1' => ['all', 'a11'];
    }

    #[DataProvider('lookAlikes')]
    public function testLookAlikesShareASkeleton(string $one, string $other): void
    {
        self::assertSame(ChatChannelName::skeleton($one), ChatChannelName::skeleton($other));
    }

    public function testDifferentNamesKeepDifferentSkeletons(): void
    {
        self::assertNotSame(ChatChannelName::skeleton('design'), ChatChannelName::skeleton('designs'));
        self::assertSame('design-review', ChatChannelName::skeleton(' Design  Review '));
    }
}
