<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Model\ChatCardAction;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.16 (Beacon spec 275): the bot identity, the `post` / `select` card actions, their options and results, and the bot
 * card message.
 */
final class ChatBotCardModelTest extends TestCase
{
    public function testBotIdentityIsPlainTextWithASameOriginAvatar(): void
    {
        $bot = new ChatBotIdentity('alerts', "  Beacon\u{202E} alerts\n", '/bot.png');
        self::assertSame('alerts', $bot->key);
        self::assertSame('Beacon  alerts', $bot->name);
        self::assertSame('B', $bot->initials());
        self::assertSame(['key' => 'alerts', 'name' => 'Beacon  alerts', 'avatar' => '/bot.png'], $bot->toArray());
        self::assertNull((new ChatBotIdentity('alerts', 'ñu', ''))->avatarUrl);
        self::assertSame('Ñ', (new ChatBotIdentity('alerts', 'ñu'))->initials());
        self::assertSame(ChatBotIdentity::NAME_MAX, mb_strlen((new ChatBotIdentity('alerts', str_repeat('x', 80)))->name));
        foreach ([['Alerts', 'x', null], ['alerts', "\u{200B}", null], ['alerts', 'x', '//evil.test/a.png'], ['alerts', 'x', 'https://evil.test/a.png']] as [$key, $name, $avatar]) {
            try {
                new ChatBotIdentity($key, $name, $avatar);
                self::fail($key . $name . $avatar);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPostAndSelectActionsHaveNoUrlNorDialog(): void
    {
        $post = ChatCardAction::post('resolve', 'Resolve');
        self::assertSame(['key' => 'resolve', 'label' => 'Resolve', 'kind' => 'post', 'url' => '', 'dialog' => false], $post->toArray());
        $select = ChatCardAction::select('assign', 'Assign');
        self::assertSame(ChatCardActionKind::Select, $select->kind);
        self::assertSame('', $select->url);
        // A URL or a dialog given with a handled kind is ignored.
        $ignored = new ChatCardAction('resolve', 'Resolve', ChatCardActionKind::Post, '//evil.test', true);
        self::assertSame('', $ignored->url);
        self::assertFalse($ignored->dialog);
        self::assertTrue((new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/x', true))->dialog);
        self::assertTrue(ChatCardActionKind::Post->isHandled());
        self::assertTrue(ChatCardActionKind::Select->isHandled());
        self::assertFalse(ChatCardActionKind::Host->isHandled());
        $this->expectException(InvalidArgumentException::class);
        ChatCardAction::post('Bad Key', 'x');
    }

    public function testOptionsAndResults(): void
    {
        $option = new ChatCardActionOption('m-ana.1:x', "Ana\u{202E}");
        self::assertSame(['value' => 'm-ana.1:x', 'label' => 'Ana'], $option->toArray());
        self::assertSame('Assigned', (new ChatCardActionResult(" Assigned\n"))->notice);
        self::assertSame('', (new ChatCardActionResult())->notice);
        self::assertSame(ChatCardActionResult::NOTICE_MAX, mb_strlen((new ChatCardActionResult(str_repeat('n', 200)))->notice));
        foreach (['', 'a b', str_repeat('v', 65), 'ñ'] as $value) {
            try {
                new ChatCardActionOption($value, 'x');
                self::fail($value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        new ChatCardActionOption('ok', ' ');
    }

    public function testBotCardMessage(): void
    {
        $conversation = ChatConversation::channel('project:acme');
        $message      = ChatMessage::botCard($conversation, '#[…](alert:a1)', '<p>slot</p>', new ChatBotIdentity('alerts', 'Beacon alerts'));
        self::assertTrue($message->isBotCard());
        self::assertSame(ChatMessage::KIND_CARD, $message->getKind());
        self::assertNull($message->getAuthor());
        self::assertSame(['key' => 'alerts', 'name' => 'Beacon alerts', 'avatar' => null], $message->getBot());
        self::assertSame(1, $message->getCardRevision());
        self::assertTrue($message->canStartThread());
        self::assertFalse($message->isPinnable());
        self::assertSame(2, $message->replaceCard('#[…](alert:a2)', '<p>slot 2</p>'));
        self::assertSame('#[…](alert:a2)', $message->getBody());
        self::assertSame('<p>slot 2</p>', $message->getBodyHtml());
        self::assertFalse($message->isEdited());
        self::assertSame(2, $message->getCardRevision());

        $text = new ChatMessage($conversation, null, 'hi', '<p>hi</p>');
        self::assertFalse($text->isBotCard());
        self::assertNull($text->getBot());
        self::assertSame(0, $text->getCardRevision());
        self::assertTrue($text->canStartThread());
    }
}
