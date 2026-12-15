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
}
