<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;

use function array_column;

/**
 * 2.51 (spec 028, point 5): with `message_menu.edit_history` on, the previous texts a delete or the history's limit
 * would drop stay stored under a hold.
 */
final class ChatHeldRevisionsTest extends HoldTestCase
{
    protected function menuConfig(): array
    {
        return ['edit_history' => ['enabled' => true, 'max_revisions' => 2]];
    }

    public function testThePreviousTextsStayUnderAHold(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'one');
        $messaging    = $this->get(ChatMessagingInterface::class);
        $kept         = $this->get(ChatHeldContentInterface::class);

        $this->hold()->conversations = [$chat->getUuid()];
        foreach (['two', 'three', 'four'] as $text) {
            $messaging->edit($ana, $chat->getUuid(), $message->getUuid(), $text);
        }
        self::assertSame(2, $this->rowsOf('nowo_chat_message_revision'), 'the history keeps its limit');
        self::assertSame(['one'], array_column($kept->previousTexts($message->getUuid()), 'text'));

        $messaging->delete($ana, $chat->getUuid(), $message->getUuid());
        self::assertSame(0, $this->rowsOf('nowo_chat_message_revision'));
        self::assertSame(['one', 'two', 'three'], array_column($kept->previousTexts($message->getUuid()), 'text'));
        self::assertSame('four', $messaging->heldBody($message->getUuid()));
    }
}
