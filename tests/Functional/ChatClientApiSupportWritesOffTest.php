<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Enum\ConversationKind;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.36: with `client_api.support` on and `client_api.writes` off (the default) the topics and the person's tickets are
 * read (`canReopen` false) and every support write answers 404 to every token and writes nothing.
 */
final class ChatClientApiSupportWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['support' => true]]);
    }

    public function testTheWritesNeedTheWriteRoutes(): void
    {
        $ana     = $this->user('Ana');
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $tickets->changeStatus($this->user('Agent Bea'), $ticket, SupportStatus::Resolved, true);
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertSame([true, false], [$me['features']['support'], $me['features']['supportWrite']]);
        self::assertCount(5, $this->ok('GET', '/api/chat/v1/support/topics', 'ana')['topics']);
        $rows = $this->ok('GET', '/api/chat/v1/support/tickets', 'ana')['tickets'];
        self::assertSame([['SUP-000001', 'resolved', false]], [[$rows[0]['number'], $rows[0]['status'], $rows[0]['canReopen']]]);

        foreach ([
            ['/support', '{}'],
            ['/support/' . $ticket->getUuid() . '/resume', '{}'],
            ['/support/' . $ticket->getUuid() . '/status', '{"status":"open"}'],
        ] as [$path, $body]) {
            self::assertError($this->call('POST', '/api/chat/v1' . $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        $this->em->clear();
        self::assertSame(SupportStatus::Resolved, $this->get(ChatConversationRepository::class)->findOneByUuid($ticket->getUuid())?->getSupportStatus());
        self::assertCount(1, $this->get(ChatConversationRepository::class)->findBy(['kind' => ConversationKind::Support]));
    }
}
