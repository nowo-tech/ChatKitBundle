<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatSupportInboxInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function assert;
use function rawurlencode;
use function str_starts_with;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * Support ticket API per profile: the requester (intake, topic, continue, reopen, own tickets), an agent (inbox
 * filters and counts, topic, status, assignment, a requester's tickets) and an outsider (404 everywhere).
 */
final class ChatSupportTicketsApiTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testRequesterAgentAndOutsider(): void
    {
        $ana      = $this->user('Ana');
        $agent    = $this->user('Agent Smith');
        $outsider = $this->user('Bob');

        // Requester: support opens the intake draft with the topics.
        $config = $this->login($ana);
        $csrf   = $config['csrf'];
        self::assertStringEndsWith('/chat/api/support/__uuid__/topic', $config['endpoints']['supportTopic']);
        $draft = $this->postJson('/chat/api/support', ['context' => ['url' => '/billing', 'label' => 'Billing']], $csrf)['conversation'];
        self::assertNull($draft['ticket']['number']);
        self::assertSame('topic', $draft['intake']['prompt']);
        self::assertSame('Support', $draft['title']);
        $this->postJson('/chat/api/conversations/' . $draft['uuid'] . '/messages', ['body' => 'Invoice 42 is wrong'], $csrf);
        $this->postJson('/chat/api/support/' . $draft['uuid'] . '/topic', ['topic' => 'nope'], $csrf);
        $this->assertStatus(422);
        self::assertSame('topic', $this->decode()['error']);
        $opened = $this->postJson('/chat/api/support/' . $draft['uuid'] . '/topic', ['topic' => 'billing'], $csrf);
        self::assertSame('SUP-000001', $opened['conversation']['ticket']['number']);
        self::assertSame('SUP-000001 · Billing', $opened['conversation']['title']);
        self::assertArrayNotHasKey('intake', $opened['conversation']);
        self::assertSame('<p><span class="nowo-chat-deco" aria-hidden="true">💳</span>Tell us the invoice number or the plan your question is about.</p>', $opened['messages'][1]['html'], 'the topic reply starts with the topic emoji');
        $ticketUuid = $draft['uuid'];
        self::assertSame(['SUP-000001'], array_column($this->getJson('/chat/api/support/tickets')['tickets'], 'number'));
        $this->postJson('/chat/api/support/' . $ticketUuid . '/topic', ['topic' => 'incident'], $csrf);
        $this->assertStatus(404, 'the requester does not change the topic of a ticket');
        $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => null], $csrf);
        $this->assertStatus(404, 'only agents assign');
        $this->postJson('/chat/api/support/' . $ticketUuid . '/status', ['status' => 'closed'], $csrf);
        $this->assertStatus(422, 'the requester only reopens');
        $this->client->request(Request::METHOD_GET, '/chat/api/support/tickets?owner=' . $agent->getChatPublicId());
        $this->assertStatus(404, 'not someone else\'s tickets');

        // Agent: inbox with topics and counts, assign, resolve.
        $agentCsrf = $this->login($agent)['csrf'];
        $inbox     = $this->getJson('/chat/api/support/inbox?status=open&topic=billing');
        self::assertSame(['Ana'], array_column($inbox['threads'], 'title'));
        self::assertSame(1, array_column($inbox['topics'], 'count', 'key')['billing']);
        self::assertSame([], $this->getJson('/chat/api/support/inbox?status=all&topic=incident')['threads']);
        $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => 'unknown'], $agentCsrf);
        $this->assertStatus(422);
        $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => $outsider->getChatPublicId()], $agentCsrf);
        $this->assertStatus(422, 'only agents are assignees');
        self::assertSame('Agent Smith', $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => $agent->getChatPublicId()], $agentCsrf)['conversation']['ticket']['assignee']['name']);
        self::assertSame('SUP-000001 · Account and access', $this->postJson('/chat/api/support/' . $ticketUuid . '/topic', ['topic' => 'account'], $agentCsrf)['conversation']['subtitle']);
        $this->postJson('/chat/api/support/' . $ticketUuid . '/status', ['status' => 'bogus'], $agentCsrf);
        $this->assertStatus(422);
        self::assertSame('resolved', $this->postJson('/chat/api/support/' . $ticketUuid . '/status', ['status' => 'resolved'], $agentCsrf)['conversation']['ticket']['status']);
        self::assertSame(['SUP-000001'], array_column($this->getJson('/chat/api/support/tickets?owner=' . $ana->getChatPublicId())['tickets'], 'number'));
        // 2.37 (audit ZOZ-I2): an unknown public id is a person without tickets (no existence oracle).
        self::assertSame(['tickets' => []], $this->getJson('/chat/api/support/tickets?owner=unknown'));
        // 2.2.1 (audit YP-I2): the directory folds case and padding; a look-alike id is the unknown id (house rule LQ).
        foreach ([strtoupper($ana->getChatPublicId()), $ana->getChatPublicId() . ' '] as $lookAlike) {
            self::assertSame(['tickets' => []], $this->getJson('/chat/api/support/tickets?owner=' . rawurlencode($lookAlike)), 'look-alike owner');
        }
        $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => 'unknown'], $agentCsrf);
        $this->assertStatus(422);
        $unknownAssignee = $this->decode();
        foreach ([strtoupper($agent->getChatPublicId()), $agent->getChatPublicId() . ' '] as $lookAlike) {
            $this->postJson('/chat/api/support/' . $ticketUuid . '/assign', ['assignee' => $lookAlike], $agentCsrf);
            $this->assertStatus(422, 'look-alike assignee');
            self::assertSame($unknownAssignee, $this->decode());
        }

        // Outsider: nothing of Ana's ticket is reachable.
        $outsiderCsrf = $this->login($outsider)['csrf'];
        foreach (['topic' => ['topic' => 'billing'], 'resume' => [], 'status' => ['status' => 'open'], 'assign' => ['assignee' => null]] as $action => $body) {
            $this->postJson('/chat/api/support/' . $ticketUuid . '/' . $action, $body, $outsiderCsrf);
            $this->assertStatus(404, $action);
        }
        $this->client->request(Request::METHOD_GET, '/chat/api/support/inbox');
        $this->assertStatus(404);
        $this->postJson('/chat/api/direct', ['userUuid' => 'unknown'], $outsiderCsrf);
        $this->assertStatus(404);
        $unknownPeer = $this->decode();
        foreach ([strtoupper($ana->getChatPublicId()), $ana->getChatPublicId() . ' '] as $lookAlike) {
            $this->postJson('/chat/api/direct', ['userUuid' => $lookAlike], $outsiderCsrf);
            $this->assertStatus(404, 'look-alike peer (audit YP-I2)');
            self::assertSame($unknownPeer, $this->decode());
        }
        $channelUuid = $this->postJson('/chat/api/direct', ['userUuid' => $ana->getChatPublicId()], $outsiderCsrf)['conversation']['uuid'];
        $this->postJson('/chat/api/support/' . $channelUuid . '/status', ['status' => 'open'], $outsiderCsrf);
        $this->assertStatus(404, 'not a support conversation');

        // Requester: resolved → "continue or new?"; Continue moves the draft text and reopens.
        $csrf  = $this->login($ana)['csrf'];
        $draft = $this->postJson('/chat/api/support', [], $csrf)['conversation'];
        self::assertSame('resume', $draft['intake']['prompt']);
        self::assertSame('SUP-000001', $draft['intake']['resume']['number']);
        $this->postJson('/chat/api/support/' . $draft['uuid'] . '/resume', [], $csrf);
        $this->assertStatus(404, 'a draft is not a ticket');
        $resumed = $this->postJson('/chat/api/support/' . $ticketUuid . '/resume', ['draft' => $draft['uuid']], $csrf)['conversation'];
        self::assertSame('open', $resumed['ticket']['status']);
        self::assertSame($ticketUuid, $this->postJson('/chat/api/support', [], $csrf)['conversation']['uuid'], 'active again');

        // Resolved long ago: read-only, Reopen refused, the question offers a new ticket only.
        $ticket = $this->get(ChatConversationRepository::class)->findOneByUuid($ticketUuid);
        assert($ticket instanceof ChatConversation);
        $resolver = $this->em->find(TestUser::class, $agent->getId());
        assert($resolver instanceof TestUser);
        $ticket->resolve($resolver, new DateTimeImmutable('-60 days'));
        $this->em->flush();
        $this->postJson('/chat/api/support/' . $ticketUuid . '/status', ['status' => 'open'], $csrf);
        $this->assertStatus(422);
        self::assertSame('read_only', $this->decode()['error']);
        $this->postJson('/chat/api/support/' . $ticketUuid . '/resume', [], $csrf);
        $this->assertStatus(422);
        self::assertFalse($this->getJson('/chat/api/conversations/' . $ticketUuid)['conversation']['canSend']);
        $draft = $this->postJson('/chat/api/support', [], $csrf)['conversation'];
        self::assertSame('topic', $draft['intake']['prompt']);
        self::assertTrue($draft['intake']['tickets'][0]['readOnly']);
    }

    /**
     * 2.37 (audit ZOZ-L2, ZOZ-L3): the dock's assign takes the client API's rules, and its resolve and reopen buttons
     * change the status on the locked row (line, events) only from the status they are offered for.
     */
    public function testDockAssignResolveAndReopenRules(): void
    {
        $ana   = $this->user('Ana');
        $agent = $this->user('Agent Smith');
        $gone  = $this->user('Agent Gone');
        $csrf  = $this->login($ana)['csrf'];
        $uuid  = $this->postJson('/chat/api/support', [], $csrf)['conversation']['uuid'];
        $this->postJson('/chat/api/conversations/' . $uuid . '/messages', ['body' => 'Help'], $csrf);
        $this->postJson('/chat/api/support/' . $uuid . '/topic', ['topic' => 'billing'], $csrf);

        $agentCsrf = $this->login($agent)['csrf'];
        self::assertSame('Agent Smith', $this->postJson('/chat/api/support/' . $uuid . '/assign', ['assignee' => $agent->getChatPublicId()], $agentCsrf)['conversation']['ticket']['assignee']['name']);
        $this->get(TestAccessPolicy::class)->unreachable = [$gone->getChatPublicId() => true];
        foreach (['empty' => '', 'number' => 5, 'boolean' => true, 'object' => ['uuid' => $agent->getChatPublicId()], 'inactive agent' => $gone->getChatPublicId()] as $case => $assignee) {
            $this->postJson('/chat/api/support/' . $uuid . '/assign', ['assignee' => $assignee], $agentCsrf);
            $this->assertStatus(422, $case);
            self::assertSame('assignee', $this->decode()['error'], $case);
        }
        self::assertSame('Agent Smith', $this->ticketRow($uuid)->getAssignee()?->getChatDisplayName(), 'nothing unassigned');
        self::assertNull($this->postJson('/chat/api/support/' . $uuid . '/assign', [], $agentCsrf)['conversation']['ticket']['assignee'], 'no field unassigns');
        $this->postJson('/chat/api/support/' . $uuid . '/assign', ['assignee' => $agent->getChatPublicId()], $agentCsrf);
        self::assertNull($this->postJson('/chat/api/support/' . $uuid . '/assign', ['assignee' => null], $agentCsrf)['conversation']['ticket']['assignee'], 'null unassigns');
        // ChatSupportTickets::assign() refuses an unreachable assignee for every caller (ChatSupportInboxInterface too).
        try {
            $this->get(ChatSupportInboxInterface::class)->assign($agent, $uuid, $gone->getChatPublicId());
            self::fail('an inactive assignee');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('assignee', $exception->getMessage());
        }

        // Resolve: a status change with its line, only from open or waiting.
        $lines = $this->statusLines($uuid);
        self::assertSame('resolved', $this->postJson('/chat/api/conversations/' . $uuid . '/resolve', [], $agentCsrf)['conversation']['supportStatus']);
        self::assertSame([...$lines, 'support.bot.status_resolved'], $this->statusLines($uuid), 'the status line');
        self::assertSame('open', $this->postJson('/chat/api/conversations/' . $uuid . '/reopen', [], $agentCsrf)['conversation']['supportStatus']);
        self::assertSame([...$lines, 'support.bot.status_resolved', 'support.bot.status_open'], $this->statusLines($uuid));
        $this->postJson('/chat/api/support/' . $uuid . '/status', ['status' => 'closed'], $agentCsrf);
        $this->assertStatus(200);
        $closed = $this->statusLines($uuid);
        self::assertSame('closed', $this->postJson('/chat/api/conversations/' . $uuid . '/resolve', [], $agentCsrf)['conversation']['supportStatus'], 'resolve leaves a closed ticket closed');
        self::assertSame('closed', $this->postJson('/chat/api/conversations/' . $uuid . '/reopen', [], $agentCsrf)['conversation']['supportStatus'], 'reopen only reopens a resolved ticket');
        self::assertSame($closed, $this->statusLines($uuid), 'nothing written');
        self::assertSame(SupportStatus::Closed, $this->ticketRow($uuid)->getSupportStatus());
    }

    private function ticketRow(string $uuid): ChatConversation
    {
        $this->em->clear();

        return $this->get(ChatConversationRepository::class)->findOneByUuid($uuid) ?? self::fail($uuid);
    }

    /**
     * @return list<string> The ticket's status lines, in order
     */
    private function statusLines(string $uuid): array
    {
        $lines = [];
        foreach ($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $this->ticketRow($uuid)], ['id' => 'ASC']) as $message) {
            if (str_starts_with($message->getBody(), 'support.bot.status_')) {
                $lines[] = $message->getBody();
            }
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function login(TestUser $user): array
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->decode();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $body, string $csrf): array
    {
        $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));

        return $this->decode();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function assertStatus(int $status, string $message = ''): void
    {
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), $message . ' ' . $this->client->getResponse()->getContent());
    }
}
