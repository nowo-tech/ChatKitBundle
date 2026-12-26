<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.46: ChatHostLink refuses an unsafe URL, label or icon in its constructor (an instance is always safe for the dock).
 */
final class ChatHostLinkTest extends TestCase
{
    public function testAValidLinkKeepsItsValues(): void
    {
        $link = new ChatHostLink('  Previous histories ', '/projects/7/chat/history?channel=ab%20c#top', 'history');

        self::assertSame('Previous histories', $link->label, 'trimmed');
        self::assertSame('/projects/7/chat/history?channel=ab%20c#top', $link->url);
        self::assertSame('history', $link->icon);
        self::assertSame(['label' => 'Previous histories', 'url' => '/projects/7/chat/history?channel=ab%20c#top', 'icon' => 'history'], $link->toArray());
        self::assertSame('/', (new ChatHostLink('Home', '/', 'a'))->url);
        self::assertSame('<b>Ünïcode &amp; HTML</b>', (new ChatHostLink('<b>Ünïcode &amp; HTML</b>', '/x', 'x-1'))->label, 'HTML is plain text here: the dock never parses it');
        self::assertSame(str_repeat('é', ChatHostLink::LABEL_MAX), (new ChatHostLink(str_repeat('é', ChatHostLink::LABEL_MAX), '/x', 'x'))->label, 'counted in characters');
        self::assertSame(str_repeat('i', 64), (new ChatHostLink('L', '/x', str_repeat('i', 64)))->icon);
        self::assertTrue(ChatHostLink::isSafeUrl('/' . str_repeat('a', ChatHostLink::URL_MAX - 1)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUrls(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['projects/7'];
        yield 'dot relative' => ['./projects'];
        yield 'protocol-relative' => ['//evil.example/x'];
        yield 'triple slash' => ['///evil.example'];
        yield 'slash backslash' => ['/\\evil.example'];
        yield 'backslash later' => ['/a\\b'];
        yield 'backslash first' => ['\\\\evil.example'];
        yield 'https' => ['https://evil.example/'];
        yield 'http same host' => ['http://localhost/chat'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript after slash trick' => [' /javascript:alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'mailto' => ['mailto:a@example.com'];
        yield 'space' => ['/a b'];
        yield 'leading space' => [' /a'];
        yield 'trailing newline' => ["/a\n"];
        yield 'tab' => ["/a\tb"];
        yield 'carriage return' => ["/a\rb"];
        yield 'nul' => ["/a\0b"];
        yield 'del' => ["/a\x7Fb"];
        yield 'escape' => ["/a\x1Bb"];
        yield 'non-ascii' => ['/café'];
        yield 'no-break space' => ["/a\u{00A0}b"];
        yield 'line separator' => ["/a\u{2028}b"];
        yield 'bidi override' => ["/a\u{202E}b"];
        yield 'c1 control' => ["/a\u{0085}b"];
        yield 'invalid utf-8' => ["/a\xC3"];
        yield 'too long' => ['/' . str_repeat('a', ChatHostLink::URL_MAX)];
    }

    #[DataProvider('unsafeUrls')]
    public function testAnUnsafeUrlIsRefused(string $url): void
    {
        self::assertFalse(ChatHostLink::isSafeUrl($url));
        $this->expectException(InvalidArgumentException::class);

        new ChatHostLink('Label', $url, 'link');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLabels(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ["  \t "];
        yield 'too long' => [str_repeat('a', ChatHostLink::LABEL_MAX + 1)];
        yield 'newline' => ["Previous\nhistories"];
        yield 'nul' => ["a\0b"];
        yield 'bidi override' => ["a\u{202E}b"];
        yield 'zero width space' => ["a\u{200B}b"];
        yield 'line separator' => ["a\u{2028}b"];
        yield 'invalid utf-8' => ["a\xC3"];
    }

    #[DataProvider('invalidLabels')]
    public function testAnInvalidLabelIsRefused(string $label): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChatHostLink($label, '/x', 'link');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIcons(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['History'];
        yield 'ux icons prefix' => ['tabler:history'];
        yield 'underscore' => ['my_icon'];
        yield 'space' => ['a b'];
        yield 'quote' => ['a"]'];
        yield 'markup' => ['<svg>'];
        yield 'too long' => [str_repeat('i', 65)];
        yield 'trailing newline' => ["link\n"];
    }

    #[DataProvider('invalidIcons')]
    public function testAnInvalidIconIsRefused(string $icon): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChatHostLink('Label', '/x', $icon);
    }
}
