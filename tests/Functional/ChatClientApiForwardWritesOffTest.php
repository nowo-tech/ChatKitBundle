<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33: with `client_api.writes` off (the default) forward is not offered even while the dock offers it: `me` says so
 * and both routes answer 404 to every token, writing nothing.
 */
final class ChatClientApiForwardWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['message_menu' => ['forward' => ['enabled' => true]]]);
    }

    public function testForwardNeedsTheWrites(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $sent = $chat->send($luis, $dm, 'hello');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        self::assertFalse($this->ok('GET', '/api/chat/v1/me', 'ana')['features']['forward']);
        self::assertError($this->call('GET', '/api/chat/v1/forward-targets', 'ana'), 404, 'not_found');
        $body = json_encode(['targets' => [['conversationUuid' => $dm->getUuid()]]], JSON_THROW_ON_ERROR);
        self::assertError($this->call('POST', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $sent->getUuid() . '/forward', 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }
}
