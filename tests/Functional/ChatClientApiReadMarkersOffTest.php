<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.30: with `message_menu.mark_unread` off, threads off (the default) and no card provider, the new client routes
 * answer 404 and `me` says so: a host that keeps those items off on the web keeps them off for clients.
 */
final class ChatClientApiReadMarkersOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['message_menu' => ['mark_unread' => false]]);
    }

    public function testTheRoutesFollowTheWebItems(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $sent = $chat->send($luis, $dm, 'hello');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana')['features'];
        self::assertSame([false, false, false, false], [$me['markUnread'], $me['threadRead'], $me['cards'], $me['cardActions']]);
        $message = '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $sent->getUuid();
        self::assertError($this->call('POST', $message . '/unread', 'ana'), 404, 'not_found');
        self::assertError($this->call('POST', $message . '/thread/read', 'ana', 'personal', '{"messageId":1}'), 404, 'not_found');
        self::assertError($this->call('GET', $message . '/cards/note/n1', 'ana'), 404, 'not_found');
    }
}
