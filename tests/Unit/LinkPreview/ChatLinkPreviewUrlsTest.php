<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\LinkPreview;

use Nowo\ChatKitBundle\LinkPreview\ChatLinkPreviewUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.35: the one rule for the URLs passed to the host's link preview provider (dock and client API).
 */
final class ChatLinkPreviewUrlsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        yield 'root-relative' => ['/projects/acme/7', true];
        yield 'https' => ['https://example.test/projects/acme/8', true];
        yield 'http, any case' => ['HTTP://example.test/x', true];
        yield 'unicode path' => ['/projects/acmé/7', true];
        yield 'at the limit' => ['/' . str_repeat('a', 499), true];
        yield 'empty' => ['', false];
        yield 'over the limit' => ['/' . str_repeat('a', 500), false];
        yield 'protocol-relative' => ['//evil.test/x', false];
        yield 'backslash host' => ['/\evil.test/x', false];
        yield 'relative' => ['projects/acme/7', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'newline' => ["/projects/acme/7\n", false];
        yield 'nul' => ["/projects/acme/\x007", false];
        yield 'delete' => ["/projects/acme/7\x7F", false];
        yield 'invalid utf-8' => ["/projects/acme/\xFF", false];
    }

    #[DataProvider('urls')]
    public function testTheRule(string $url, bool $accepted): void
    {
        self::assertSame($accepted, ChatLinkPreviewUrls::accepts($url));
    }
}
