<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.37: with `client_api.support` on and `client_api.support_agents` off (the default) every inbox route answers 404 to
 * an agent's token holding every scope, with the writes on, and writes nothing; `me` says so. The requester's routes
 * still answer.
 */
final class ChatClientApiSupportAgentOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['writes' => true, 'support' => true]]);
    }

    public function testEveryRouteNeedsTheSwitch(): void
    {
        $ana     = $this->user('Ana');
        $agent   = $this->user('Agent Bea');
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $this->tokens()->grant('bea', $agent, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-bea');
        $me = $this->ok('GET', '/api/chat/v1/me', 'bea');
        self::assertSame([true, false, false], [$me['features']['support'], $me['features']['supportInbox'], $me['features']['supportInboxWrite']]);

        foreach ([
            ['GET', '/support/inbox', null],
            ['GET', '/support/inbox/' . $ticket->getUuid(), null],
            ['GET', '/support/agents', null],
            ['POST', '/support/inbox/' . $ticket->getUuid() . '/status', '{"status":"closed"}'],
            ['POST', '/support/inbox/' . $ticket->getUuid() . '/assign', '{"assignee":null}'],
            ['POST', '/support/inbox/' . $ticket->getUuid() . '/topic', '{"topic":"incident"}'],
        ] as [$method, $path, $body]) {
            self::assertError($this->call($method, '/api/chat/v1' . $path, 'bea', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        $this->em->clear();
        $stored = $this->get(ChatConversationRepository::class)->findOneByUuid($ticket->getUuid());
        self::assertSame([SupportStatus::Open, 'billing'], [$stored?->getSupportStatus(), $stored?->getTicketTopic()]);
        self::assertSame(['tickets' => []], $this->ok('GET', '/api/chat/v1/support/tickets', 'bea'), 'the requester\'s routes still answer');
    }
}
