<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_column;
use function array_map;

/**
 * 2.37: with both support switches on, `client_api.writes` off (the default) and no context policy: the inbox is read
 * with the web's counters and requester counts (no context narrows them), and every agent's change answers 404 and
 * writes nothing.
 */
final class ChatClientApiSupportAgentWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['context_policy' => null, 'support' => true, 'support_agents' => true]]);
    }

    public function testTheInboxIsReadOnly(): void
    {
        $ana     = $this->user('Ana');
        $agent   = $this->user('Agent Bea');
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $this->get(ChatService::class)->send($ana, $ticket, 'Help');
        $second = ChatConversation::support($ana);
        $this->em->persist($second);
        $this->em->flush();
        $tickets->chooseTopic($ana, $second, 'incident');
        $tickets->changeStatus($agent, $second, SupportStatus::Waiting, true);
        $this->tokens()->grant('bea', $agent, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-bea');

        $me = $this->ok('GET', '/api/chat/v1/me', 'bea', null);
        self::assertSame([true, false], [$me['features']['supportInbox'], $me['features']['supportInboxWrite']]);
        $inbox = $this->ok('GET', '/api/chat/v1/support/inbox', 'bea', null);
        self::assertSame([[$ticket->getUuid(), 2]], array_map(static fn (array $row): array => [$row['conversation']['uuid'], $row['requesterTickets']], $inbox['tickets']), 'the web\'s requester count');
        self::assertSame([1, false], [$inbox['counts']['open'], $inbox['counts']['capped']]);
        self::assertSame(1, array_column($inbox['counts']['topics'], 'count', 'key')['incident'], 'open and waiting per topic, as the web');

        foreach ([
            ['/support/inbox/' . $ticket->getUuid() . '/status', '{"status":"closed"}'],
            ['/support/inbox/' . $ticket->getUuid() . '/assign', '{"assignee":null}'],
            ['/support/inbox/' . $ticket->getUuid() . '/topic', '{"topic":"incident"}'],
        ] as [$path, $body]) {
            self::assertError($this->call('POST', '/api/chat/v1' . $path, 'bea', null, $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        $this->em->clear();
        self::assertSame(SupportStatus::Open, $this->get(ChatConversationRepository::class)->findOneByUuid($ticket->getUuid())?->getSupportStatus());
    }
}
