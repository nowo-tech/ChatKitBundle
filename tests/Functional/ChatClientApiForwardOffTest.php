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
 * 2.33: with `message_menu.forward` off (the default) the client API offers no forward, whatever the token and the writes
 * switch: `me.features.forward` is false and both routes answer 404 without writing anything.
 */
final class ChatClientApiForwardOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['writes' => true]]);
    }

    public function testForwardIsNotOffered(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $sent = $chat->send($luis, $dm, 'hello');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertFalse($me['features']['forward']);
        self::assertArrayNotHasKey('forwardMaxTargets', $me['limits']);
        self::assertError($this->call('GET', '/api/chat/v1/forward-targets', 'ana'), 404, 'not_found');
        $body = json_encode(['targets' => [['conversationUuid' => $dm->getUuid()]]], JSON_THROW_ON_ERROR);
        self::assertError($this->call('POST', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $sent->getUuid() . '/forward', 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }
}
