<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.36: with `client_api.support` off (the default) every own-ticket route answers 404 to every token, with the writes
 * on, and writes nothing; `me` says so. The 2.4 routes still list and open a support conversation the person may read.
 */
final class ChatClientApiSupportOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['writes' => true]]);
    }

    public function testEveryRouteNeedsTheSwitch(): void
    {
        $ana     = $this->user('Ana');
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertSame([false, false], [$me['features']['support'], $me['features']['supportWrite']]);

        foreach ([
            ['GET', '/support/topics', null],
            ['GET', '/support/tickets', null],
            ['POST', '/support', '{}'],
            ['POST', '/support/' . $ticket->getUuid() . '/topic', '{"topic":"incident"}'],
            ['POST', '/support/' . $ticket->getUuid() . '/resume', '{}'],
            ['POST', '/support/' . $ticket->getUuid() . '/status', '{"status":"open"}'],
        ] as [$method, $path, $body]) {
            self::assertError($this->call($method, '/api/chat/v1' . $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertSame('SUP-000001', $this->ok('GET', '/api/chat/v1/conversations/' . $ticket->getUuid(), 'ana')['conversation']['ticket']['number']);
        self::assertSame(1, $this->get(ChatSupportTickets::class)->open($ana)->getTicketNumber(), 'nothing new was opened');
    }
}
