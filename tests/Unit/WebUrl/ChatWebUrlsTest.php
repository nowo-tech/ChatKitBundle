<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\WebUrl;

use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;
use Nowo\ChatKitBundle\WebUrl\ChatWebUrls;
use Nowo\ChatKitBundle\WebUrl\NullChatWebUrlResolver;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.18: the default resolver answers nothing, and only absolute `https:` / `http:` URLs with a host are handed out.
 */
final class ChatWebUrlsTest extends TestCase
{
    public function testTheDefaultAnswersNothingAndIsNotAsked(): void
    {
        $null = new NullChatWebUrlResolver();
        self::assertNull($null->urlFor(new ChatWebUrlTarget(ChatWebUrlTarget::CONVERSATION, 'u1', 'c1', 'direct')));
        self::assertFalse((new ChatWebUrls($null))->isEnabled());
    }

    public function testOnlyAbsoluteHttpUrlsWithAHostAreAcceptable(): void
    {
        foreach (['https://chat.example.test/messages/c1#m-1', 'HTTPS://chat.example.test', 'http://chat.internal:8080/x?y=1'] as $url) {
            self::assertTrue(ChatWebUrls::isAcceptable($url), $url);
        }
        foreach (['', '/messages/c1', '//chat.example.test/x', 'javascript:alert(1)', 'data:text/html,x', 'mailto:a@example.test', 'https://', 'http:///x', 'https://user:secret@chat.example.test/', 'https://chat.example.test/a b', "https://chat.example.test/\t", "https://chat.example.test/\x7F", 'https://chat.example.test/' . str_repeat('a', ChatWebUrls::MAX_LENGTH)] as $url) {
            self::assertFalse(ChatWebUrls::isAcceptable($url), $url);
        }
    }

    /**
     * 2.18.1 (audit ZKA-L1): no backslash, an ASCII (punycode) host, no Unicode control, format or separator character.
     */
    public function testLookAlikeAndInvisibleCharactersAreRefused(): void
    {
        foreach ([
            'https://evil.example\\good.example',
            'https://good.example/a\\b',
            "https://\u{0430}\u{0440}\u{0440}\u{04CF}\u{0435}.com/",
            "https://good.example/\u{202E}moc.live",
            "https://good.example/\u{2028}x",
            "https://good.example/\u{0085}x",
            "https://good.example/\u{200B}x",
            "https://good.example/\u{00A0}x",
            "https://good.example/\xC3",
        ] as $url) {
            self::assertFalse(ChatWebUrls::isAcceptable($url), $url);
        }
        // Punycode hosts and non-ASCII paths stay valid; a `@` after the host never changes it (documented in PHPDoc).
        foreach (['https://xn--80ak6aa92e.com/', "https://good.example/caf\u{00E9}", 'https://good.example#@evil.example', 'https://good.example/#@evil.example', 'https://good.example/?to=@evil.example'] as $url) {
            self::assertTrue(ChatWebUrls::isAcceptable($url), $url);
        }
    }
}
