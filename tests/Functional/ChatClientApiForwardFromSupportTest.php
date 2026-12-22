<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Response;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33 (audit ZOV-I3): with `message_menu.forward.from_support` on, a ticket's message is forwarded through the client
 * API as on the web (the positive control of the 404 `ChatClientApiForwardTest` pins to the rule when it is off).
 */
final class ChatClientApiForwardFromSupportTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true],
            'message_menu' => ['forward' => ['enabled' => true, 'from_support' => true]],
        ]);
    }

    public function testATicketsMessageIsForwarded(): void
    {
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $chat   = $this->get(ChatService::class);
        $dm     = $chat->openDirect($ana, $luis);
        $ticket = $chat->openSupport($luis);
        $asked  = $chat->send($luis, $ticket, 'help');
        $this->tokens()->grant('luis', $luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-luis');
        $response = $this->call('POST', '/api/chat/v1/conversations/' . $ticket->getUuid() . '/messages/' . $asked->getUuid() . '/forward', 'luis', 'personal', json_encode(['targets' => [['conversationUuid' => $dm->getUuid()]]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'k-1']);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($dm->getUuid(), self::decode($response)['messages'][0]['conversation']['uuid']);
    }
}
