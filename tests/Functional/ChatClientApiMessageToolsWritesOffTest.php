<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.32: with `client_api.writes` off (the default) save and pin answer 404 to every token, `me` says so and `canPin` is
 * false; the reads (info, the Saved list, pins, links) still answer.
 */
final class ChatClientApiMessageToolsWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['message_menu' => ['save' => ['enabled' => true], 'message_info' => ['enabled' => true]]]);
    }

    public function testWritesAreRefusedReadsAnswer(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $sent = $chat->send($luis, $dm, 'hello');
        $mine = $chat->send($ana, $dm, 'mine');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana')['features'];
        self::assertSame([true, false, true, false, true], [$me['saved'], $me['save'], $me['pins'], $me['pin'], $me['messageInfo']]);
        $message = '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $sent->getUuid();
        foreach ([['PUT', '/save'], ['DELETE', '/save'], ['POST', '/pin'], ['DELETE', '/pin']] as [$method, $path]) {
            self::assertError($this->call($method, $message . $path, 'ana', 'personal', null, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertSame(['pins' => [], 'canPin' => false], $this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/pins', 'ana'));
        self::assertSame(['items' => [], 'nextCursor' => null], $this->ok('GET', '/api/chat/v1/saved', 'ana'));
        self::assertSame('people', $this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $mine->getUuid() . '/info', 'ana')['mode']);
        self::assertSame(0, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_saved_message') + 0);
    }
}
