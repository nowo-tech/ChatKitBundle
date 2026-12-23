<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_column;
use function array_filter;
use function count;
use function in_array;

/**
 * 2.37 (spec 022 Q12, audit ZOZ-M1): with `client_api.agent_tickets_need_support`, other people's support conversations
 * need `chat:support` on the general client API routes; an agent's chatting token is a requester like any other there,
 * and the person's own tickets and every other conversation are unaffected.
 */
final class ChatClientApiAgentTicketsNeedSupportTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $bea;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'support' => true, 'support_agents' => true, 'agent_tickets_need_support' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana = $this->user('Ana');
        $this->bea = $this->user('Agent Bea');
        $this->tokens()->grant('bea-chat', $this->bea, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-bea-chat');
        $this->tokens()->grant('bea-support', $this->bea, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-bea-support');
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
    }

    public function testOtherPeoplesTicketsNeedChatSupport(): void
    {
        $ticket = $this->ticket($this->ana, 'Wrong invoice');
        $draft  = $this->get(ChatSupportTickets::class)->open($this->user('Carla'));
        $this->get(ChatService::class)->send($this->user('Carla'), $draft, 'Before a topic');
        $own    = $this->ticket($this->bea, 'The agent asks for help too');
        $direct = $this->get(ChatService::class)->openDirect($this->bea, $this->ana);
        $this->get(ChatService::class)->send($this->bea, $direct, 'Hi');

        // Without chat:support: a requester's view; other people's tickets and drafts are neither listed nor reachable.
        $listed = array_column($this->ok('GET', self::API . '/conversations', 'bea-chat')['conversations'], 'uuid');
        self::assertFalse(in_array($ticket, $listed, true), 'another person\'s ticket is not listed');
        self::assertFalse(in_array($draft->getUuid(), $listed, true), 'nor an intake draft');
        self::assertTrue(in_array($own, $listed, true), 'the agent\'s own ticket is');
        self::assertTrue(in_array($direct->getUuid(), $listed, true), 'other conversations are unaffected');
        $this->denied = [];
        foreach ([$ticket, $draft->getUuid()] as $uuid) {
            self::assertError($this->call('GET', self::API . '/conversations/' . $uuid, 'bea-chat'), 404, 'not_found');
            self::assertError($this->call('GET', self::API . '/conversations/' . $uuid . '/messages', 'bea-chat'), 404, 'not_found');
            self::assertError($this->call('POST', self::API . '/conversations/' . $uuid . '/messages', 'bea-chat', 'personal', '{"text":"From a chat token"}', ['Idempotency-Key' => 'k-' . $uuid]), 404, 'not_found');
        }
        self::assertCount(6, $this->denied, 'audited');
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $own . '/messages', 'bea-chat')->getStatusCode());
        self::assertSame(1, $this->messages($ticket), 'nothing posted');

        // With chat:support: the web's agent access.
        $listed = array_column($this->ok('GET', self::API . '/conversations', 'bea-support')['conversations'], 'uuid');
        self::assertTrue(in_array($ticket, $listed, true));
        self::assertTrue(in_array($draft->getUuid(), $listed, true));
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $ticket . '/messages', 'bea-support')->getStatusCode());
        self::assertSame(201, $this->call('POST', self::API . '/conversations/' . $ticket . '/messages', 'bea-support', 'personal', '{"text":"From the support token"}', ['Idempotency-Key' => 'k-support'])->getStatusCode());
        self::assertSame(2, $this->messages($ticket));

        // A requester keeps their own tickets.
        self::assertTrue(in_array($ticket, array_column($this->ok('GET', self::API . '/conversations', 'ana')['conversations'], 'uuid'), true));
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $ticket . '/messages', 'ana')->getStatusCode());
    }

    /** A ticket of the requester with one message; its uuid. */
    private function ticket(TestUser $requester, string $text): string
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($requester);
        $tickets->chooseTopic($requester, $ticket, 'billing');
        $this->get(ChatService::class)->send($requester, $ticket, $text);

        return $ticket->getUuid();
    }

    /** The ticket's messages written by a person (not the bot lines and automatic replies). */
    private function messages(string $uuid): int
    {
        $this->em->clear();
        $conversation = $this->em->getRepository(ChatConversation::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(ChatConversation::class, $conversation);

        return count(array_filter($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation]), static fn (ChatMessage $message): bool => $message->getAuthor() !== null && !$message->isBot()));
    }
}
