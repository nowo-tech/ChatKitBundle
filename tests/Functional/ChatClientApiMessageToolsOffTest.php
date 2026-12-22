<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.32: with save, message info and edit history off (the defaults) the message tools that follow them answer 404 and
 * `me` says so, even to a token that may write; pins and links stay (the dock offers them always).
 */
final class ChatClientApiMessageToolsOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['writes' => true]]);
    }

    public function testTheRoutesFollowTheWebItems(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $mine = $chat->send($ana, $dm, 'hello');
        $chat->edit($mine, 'hello again');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana')['features'];
        self::assertSame(
            ['messageInfo' => false, 'editHistory' => false, 'saved' => false, 'save' => false, 'pins' => true, 'pin' => true, 'messageLinks' => true],
            [
                'messageInfo' => $me['messageInfo'], 'editHistory' => $me['editHistory'], 'saved' => $me['saved'], 'save' => $me['save'],
                'pins'        => $me['pins'], 'pin' => $me['pin'], 'messageLinks' => $me['messageLinks'],
            ],
        );
        $message = '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $mine->getUuid();
        self::assertError($this->call('GET', $message . '/info', 'ana'), 404, 'not_found');
        self::assertError($this->call('GET', $message . '/revisions', 'ana'), 404, 'not_found');
        self::assertError($this->call('PUT', $message . '/save', 'ana', 'personal', null, ['Idempotency-Key' => 'k']), 404, 'not_found');
        self::assertError($this->call('GET', '/api/chat/v1/saved', 'ana'), 404, 'not_found');
        // Without the host's web URL resolver: no webUrl, the page path stays.
        self::assertSame(['webUrl' => null, 'path' => '/chat/' . $dm->getUuid() . '?message=' . $mine->getUuid()], $this->ok('GET', $message . '/link', 'ana'));
        self::assertTrue($this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/pins', 'ana')['canPin']);
    }
}
