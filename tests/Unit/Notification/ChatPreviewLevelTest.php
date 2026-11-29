<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Notification;

use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Notification\NoChatConversationContext;
use Nowo\ChatKitBundle\Notification\NoChatPreviewMaximum;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.11: the preview levels, their clamp, the default maximum and the grapheme cut.
 */
final class ChatPreviewLevelTest extends TestCase
{
    public function testLevelsAreOrderedAndClamped(): void
    {
        self::assertSame(ChatPreviewLevel::None, ChatPreviewLevel::fromQuery(null));
        self::assertSame(ChatPreviewLevel::None, ChatPreviewLevel::fromQuery('TEXT'));
        self::assertSame(ChatPreviewLevel::None, ChatPreviewLevel::fromQuery(['text']));
        self::assertSame(ChatPreviewLevel::Sender, ChatPreviewLevel::fromQuery('sender'));
        self::assertSame(ChatPreviewLevel::Text, ChatPreviewLevel::fromQuery('text'));
        self::assertSame([0, 1, 2], [ChatPreviewLevel::None->rank(), ChatPreviewLevel::Sender->rank(), ChatPreviewLevel::Text->rank()]);
        foreach (ChatPreviewLevel::cases() as $requested) {
            self::assertSame($requested, $requested->clamp(null));
            foreach (ChatPreviewLevel::cases() as $maximum) {
                $effective = $requested->clamp($maximum);
                self::assertSame(min($requested->rank(), $maximum->rank()), $effective->rank());
                self::assertSame($effective, $maximum->stricterOf($requested));
            }
        }
    }

    public function testTheDefaultHasNoMaximum(): void
    {
        self::assertNull((new NoChatPreviewMaximum())->maximumFor($this->createStub(ChatUserInterface::class), new ChatClientConversationRef('u', 'direct')));
        self::assertNull((new NoChatConversationContext())->contextKeyOf(new ChatClientConversationRef('u', 'direct')));
    }

    public function testTheCutKeepsGraphemeClusters(): void
    {
        self::assertNull(ChatNotificationPreviews::cut(" \n "));
        self::assertSame('short', ChatNotificationPreviews::cut(' short '));
        self::assertSame(str_repeat('a', 100), ChatNotificationPreviews::cut(str_repeat('a', 100)));
        self::assertSame(str_repeat('a', 99) . '…', ChatNotificationPreviews::cut(str_repeat('a', 101)));
        self::assertSame(str_repeat('e' . "\u{301}", 99) . '…', ChatNotificationPreviews::cut(str_repeat('e' . "\u{301}", 120)));
    }
}
