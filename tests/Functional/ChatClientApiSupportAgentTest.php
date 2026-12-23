<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientSupportAgentController;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Event\ChatSupportStatusChangedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketAssignedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketReopenedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketStatusChangedEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatSupportScope;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_fill;
use function array_map;
use function array_slice;
use function assert;
use function json_encode;
use function str_repeat;
use function str_starts_with;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * 2.37 (spec 022): the support agents' inbox through the client API — the inbox, one ticket, the agents, and an agent's
 * status, assignment and topic changes, with the web's rules, keys and replays, the token's `chat:support`, the
 * request's context, and the audited 404 for anybody who is not an agent.
 */
final class ChatClientApiSupportAgentTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RWS = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE, ChatClientPrincipal::SCOPE_SUPPORT];

    private TestUser $ana;

    private TestUser $carla;

    private TestUser $bea;

    private TestUser $luis;

    /** @var list<ChatClientApiWriteEvent> */
    private array $writes = [];

    /** @var list<object> */
    private array $ticketEvents = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'support' => true, 'support_agents' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana   = $this->user('Ana');
        $this->carla = $this->user('Carla');
        $this->bea   = $this->user('Agent Bea');
        $this->luis  = $this->user('Agent Luis');
        $this->tokens()->grant('bea', $this->bea, self::RWS, null, 'tok-bea');
        $this->tokens()->grant('bea-read', $this->bea, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-bea-read');
        $this->tokens()->grant('bea-chat', $this->bea, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-bea-chat');
        $this->tokens()->grant('luis', $this->luis, self::RWS, null, 'tok-luis');
        $this->tokens()->grant('ana', $this->ana, self::RWS, null, 'tok-ana');
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->writes[] = $event;
        });
        foreach ([SupportTicketStatusChangedEvent::class, SupportTicketReopenedEvent::class, ChatSupportStatusChangedEvent::class, SupportTicketAssignedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event): void {
                $this->ticketEvents[] = $event;
            });
        }
    }

    public function testMeAdvertisesTheInbox(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'bea');
        self::assertSame([true, true], [$me['features']['supportInbox'], $me['features']['supportInboxWrite']]);
        self::assertSame([50, 80, 200, 190], [$me['limits']['supportInboxPageMax'], $me['limits']['supportInboxSearchMaxLength'], $me['limits']['supportAgentsMax'], $me['limits']['supportAssigneeMaxLength']]);
        $read = $this->ok('GET', self::API . '/me', 'bea-read')['features'];
        self::assertSame([true, false], [$read['supportInbox'], $read['supportInboxWrite']], 'without chat:write the inbox is read only');
        $chat = $this->ok('GET', self::API . '/me', 'bea-chat')['features'];
        self::assertSame([false, false], [$chat['supportInbox'], $chat['supportInboxWrite']], 'a chatting token gets no inbox');
        $ana = $this->ok('GET', self::API . '/me', 'ana')['features'];
        self::assertSame([true, false, false], [$ana['support'], $ana['supportInbox'], $ana['supportInboxWrite']], 'not an agent');
    }

    public function testTheInboxAsTheWeb(): void
    {
        $billing  = $this->ticket($this->ana, 'billing', 'Wrong invoice');
        $incident = $this->ticket($this->carla, 'incident', 'It is down');
        $this->tickets()->changeStatus($this->bea, $this->conversation($incident), SupportStatus::Waiting, true);
        $this->tickets()->open($this->user('Dan'));
        $billingTwo = $this->ticket($this->ana, 'billing', 'Second');
        $this->tickets()->changeStatus($this->bea, $this->conversation($billingTwo), SupportStatus::Closed, true);

        $inbox = $this->ok('GET', self::API . '/support/inbox', 'bea');
        self::assertSame([$billing], array_map(static fn (array $row): string => $row['conversation']['uuid'], $inbox['tickets']), 'open tickets by default; an empty draft is not listed');
        $row = $inbox['tickets'][0];
        self::assertSame(['support', 'SUP-000001', 'billing', 'open'], [$row['conversation']['kind'], $row['ticket']['number'], $row['ticket']['topic'], $row['ticket']['status']]);
        self::assertSame(['uuid' => $this->ana->getChatPublicId(), 'name' => 'Ana', 'email' => 'ana@example.test'], $row['requester']);
        self::assertSame([$this->ana->getChatPublicId(), null], [$row['ticket']['requester']['uuid'], $row['ticket']['assignee']]);
        self::assertNull($row['requesterTickets'], 'not counted in a context');
        self::assertArrayHasKey('supportContext', $row);
        self::assertSame(['open' => 1, 'capped' => false], ['open' => $inbox['counts']['open'], 'capped' => $inbox['counts']['capped']]);
        self::assertSame(['incident' => 1, 'billing' => 1, 'how_to' => 0, 'account' => 0, 'other' => 0], array_column($inbox['counts']['topics'], 'count', 'key'), 'open and waiting per topic');

        self::assertSame([$incident], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=waiting', 'bea')['tickets'], 'conversation'), 'uuid'));
        self::assertSame([$billingTwo], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=closed', 'bea')['tickets'], 'conversation'), 'uuid'));
        self::assertCount(3, $this->ok('GET', self::API . '/support/inbox?status=all', 'bea')['tickets']);
        self::assertSame([$incident], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=all&q=CARLA', 'bea')['tickets'], 'conversation'), 'uuid'), 'the requester\'s name');
        self::assertSame([$incident], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=all&q=carla%40example', 'bea')['tickets'], 'conversation'), 'uuid'), 'the requester\'s e-mail');
        self::assertSame([$incident], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=all&topic=incident', 'bea')['tickets'], 'conversation'), 'uuid'));
        self::assertSame([$billing], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=nope', 'bea')['tickets'], 'conversation'), 'uuid'), 'an unknown filter is open, as the web');
        self::assertCount(1, $this->ok('GET', self::API . '/support/inbox?status=all&limit=1', 'bea')['tickets']);
        foreach (['0', '51', 'x', '-1'] as $limit) {
            self::assertError($this->call('GET', self::API . '/support/inbox?limit=' . $limit, 'bea'), 400, 'invalid_limit');
        }
        $this->tickets()->assign($this->bea, $this->conversation($billing), $this->bea);
        self::assertSame([$billing], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=mine', 'bea')['tickets'], 'conversation'), 'uuid'));
        self::assertSame([], $this->ok('GET', self::API . '/support/inbox?status=mine', 'luis')['tickets']);
        self::assertSame([$incident], array_column(array_column($this->ok('GET', self::API . '/support/inbox?status=unassigned', 'bea')['tickets'], 'conversation'), 'uuid'));

        // One ticket, with the requester's other tickets.
        $one = $this->ok('GET', self::API . '/support/inbox/' . $billing, 'bea');
        self::assertSame([$billing, 'SUP-000001', 'Agent Bea'], [$one['conversation']['uuid'], $one['ticket']['number'], $one['ticket']['assignee']['name']]);
        self::assertSame(['SUP-000003'], array_column($one['otherTickets'], 'number'));
        self::assertError($this->call('GET', self::API . '/support/inbox/00000000-0000-4000-8000-000000000000', 'bea'), 404, 'not_found');
        $direct = $this->get(ChatService::class)->openDirect($this->bea, $this->ana);
        self::assertError($this->call('GET', self::API . '/support/inbox/' . $direct->getUuid(), 'bea'), 404, 'not_found');
        $draft = $this->tickets()->open($this->user('Eve'));
        self::assertError($this->call('GET', self::API . '/support/inbox/' . $draft->getUuid(), 'bea'), 404, 'not_found');

        // The agents a ticket may be assigned to.
        $this->get(TestAccessPolicy::class)->unreachable = [$this->user('Agent Gone')->getChatPublicId() => true];
        self::assertSame([['uuid' => $this->bea->getChatPublicId(), 'name' => 'Agent Bea'], ['uuid' => $this->luis->getChatPublicId(), 'name' => 'Agent Luis']], $this->ok('GET', self::API . '/support/agents', 'bea')['agents']);
    }

    public function testAnAgentChangesATicketAsTheWeb(): void
    {
        $uuid   = $this->ticket($this->ana, 'billing', 'Wrong invoice');
        $status = self::API . '/support/inbox/' . $uuid . '/status';
        self::assertError($this->call('POST', $status, 'bea', 'personal', '{"status":"waiting"}'), 400, 'idempotency_key_required');
        self::assertError($this->write($status, 'bea', 'bad key', ['status' => 'waiting']), 400, 'idempotency_key_invalid');
        self::assertError($this->write($status, 'bea', 's1', []), 422, 'status');
        self::assertError($this->write($status, 'bea', 's1', ['status' => 'done']), 422, 'status');
        self::assertError($this->write($status, 'bea', 's1', ['status' => 1]), 422, 'status');
        self::assertError($this->write($status, 'bea', 's1', ['status' => 'waiting', 'note' => 'x']), 422, 'unsupported_field');
        self::assertError($this->call('POST', $status, 'bea', 'personal', '[1]', ['Idempotency-Key' => 's1']), 400, 'invalid_json');
        self::assertError($this->call('POST', $status, 'bea', 'personal', str_repeat(' ', 2049), ['Idempotency-Key' => 's1']), 400, 'invalid_json');

        // Status: the web's line and events, once per key.
        $this->ticketEvents = [];
        $this->writes       = [];
        $closed             = self::decode($this->write($status, 'bea', 's1', ['status' => 'closed']));
        self::assertSame([true, false, 'closed', 'closed'], [$closed['changed'], $closed['replayed'], $closed['ticket']['status'], $closed['conversation']['ticket']['status']]);
        self::assertSame([SupportTicketStatusChangedEvent::class], $this->eventClasses());
        $event = $this->firstTicketEvent();
        self::assertInstanceOf(SupportTicketStatusChangedEvent::class, $event);
        self::assertEquals(new ChatSupportScope(true, 'personal'), $event->scope, 'the listeners learn the change came through the client API');
        self::assertSame([[ChatClientApiWriteEvent::SUPPORT_AGENT_STATUS, $uuid, false]], $this->writeEvents());
        $replay = self::decode($this->write($status, 'bea', 's1', ['status' => 'closed']));
        self::assertSame([true, true], [$replay['changed'], $replay['replayed']]);
        self::assertCount(1, $this->ticketEvents, 'a replay changes nothing');
        self::assertError($this->write($status, 'bea', 's1', ['status' => 'open']), 422, 'idempotency_mismatch');
        self::assertSame([false, false], [self::decode($this->write($status, 'bea', 's2', ['status' => 'closed']))['changed'], false]);
        // An agent reopens a closed ticket (no read-only rule for agents, as on the web).
        $this->ticketEvents = [];
        self::assertTrue(self::decode($this->write($status, 'luis', 's3', ['status' => 'open']))['changed']);
        self::assertSame([SupportTicketStatusChangedEvent::class, SupportTicketReopenedEvent::class], $this->eventClasses());
        $this->ticketEvents = [];
        self::assertTrue(self::decode($this->write($status, 'luis', 's4', ['status' => 'resolved']))['changed']);
        self::assertSame([SupportTicketStatusChangedEvent::class, ChatSupportStatusChangedEvent::class], $this->eventClasses());
        self::assertSame(['support.bot.status_closed', 'support.bot.status_open', 'support.bot.status_resolved'], $this->botLines($uuid, 'support.bot.status_'));

        // Assign: only an agent the directory finds exactly, reachable.
        $assign = self::API . '/support/inbox/' . $uuid . '/assign';
        self::assertError($this->write($assign, 'bea', 'a1', []), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => 5]), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => '']), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => 'no one']), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => '00000000-0000-4000-8000-000000000000']), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => $this->ana->getChatPublicId()]), 422, 'assignee');
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => strtoupper($this->luis->getChatPublicId())]), 422, 'assignee');
        $gone                                            = $this->user('Agent Gone');
        $this->get(TestAccessPolicy::class)->unreachable = [$gone->getChatPublicId() => true];
        self::assertError($this->write($assign, 'bea', 'a1', ['assignee' => $gone->getChatPublicId()]), 422, 'assignee');
        $this->ticketEvents = [];
        $this->writes       = [];
        $assigned           = self::decode($this->write($assign, 'bea', 'a1', ['assignee' => $this->luis->getChatPublicId()]));
        self::assertSame([true, false, 'Agent Luis'], [$assigned['changed'], $assigned['replayed'], $assigned['ticket']['assignee']['name']]);
        self::assertSame([SupportTicketAssignedEvent::class], $this->eventClasses());
        self::assertSame([[ChatClientApiWriteEvent::SUPPORT_AGENT_ASSIGN, $uuid, false]], $this->writeEvents());
        self::assertTrue(self::decode($this->write($assign, 'bea', 'a1', ['assignee' => $this->luis->getChatPublicId()]))['replayed']);
        self::assertFalse(self::decode($this->write($assign, 'luis', 'a2', ['assignee' => $this->luis->getChatPublicId()]))['changed'], 'already assigned');
        $unassigned = self::decode($this->write($assign, 'luis', 'a3', ['assignee' => null]));
        self::assertSame([true, null], [$unassigned['changed'], $unassigned['ticket']['assignee']]);
        self::assertSame(['support.bot.assigned', 'support.bot.unassigned'], array_slice($this->botLines($uuid, 'support.bot.'), 3));

        // Topic: the web's line, on a ticket only.
        $topic = self::API . '/support/inbox/' . $uuid . '/topic';
        self::assertError($this->write($topic, 'bea', 't1', []), 422, 'topic');
        self::assertError($this->write($topic, 'bea', 't1', ['topic' => 'nope']), 422, 'topic');
        self::assertError($this->write($topic, 'bea', 't1', ['topic' => str_repeat('a', 65)]), 422, 'topic');
        $changed = self::decode($this->write($topic, 'bea', 't1', ['topic' => 'incident']));
        self::assertSame([true, false, 'incident'], [$changed['changed'], $changed['replayed'], $changed['ticket']['topic']]);
        self::assertCount(1, $changed['messages'], 'the "topic changed" line');
        $again = self::decode($this->write($topic, 'bea', 't1', ['topic' => 'incident']));
        self::assertSame([true, true, array_column($changed['messages'], 'uuid')], [$again['changed'], $again['replayed'], array_column($again['messages'], 'uuid')]);
        self::assertSame([false, []], [self::decode($this->write($topic, 'bea', 't2', ['topic' => 'incident']))['changed'], self::decode($this->write($topic, 'bea', 't2', ['topic' => 'incident']))['messages']]);
        self::assertSame(['support.bot.topic_changed'], $this->botLines($uuid, 'support.bot.topic'));

        // A draft is not a ticket: its topic and status are the requester's.
        $draft = $this->tickets()->open($this->carla);
        $this->get(ChatService::class)->send($this->carla, $draft, 'Hello?');
        foreach (['status' => ['status' => 'closed'], 'assign' => ['assignee' => null], 'topic' => ['topic' => 'billing']] as $route => $body) {
            self::assertError($this->write(self::API . '/support/inbox/' . $draft->getUuid() . '/' . $route, 'bea', 'd-' . $route, $body), 404, 'not_found');
        }
        self::assertTrue($this->conversation($draft->getUuid())->isSupportDraft());
    }

    public function testNobodyButAnAgent(): void
    {
        $uuid         = $this->ticket($this->carla, 'billing', 'Help');
        $this->denied = [];
        foreach ($this->routes($uuid) as [$method, $path, $body]) {
            self::assertError($this->call($method, self::API . $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertSame(array_fill(0, 6, 'not_found'), array_map(static fn (ChatClientApiDeniedEvent $event): string => $event->reason, $this->denied), 'audited');
        // An agent without chat:support, or without chat:write for a change: 403.
        foreach ($this->routes($uuid) as [$method, $path, $body]) {
            self::assertError($this->call($method, self::API . $path, 'bea-chat', 'personal', $body, ['Idempotency-Key' => 'k']), 403, 'insufficient_scope');
        }
        foreach (array_slice($this->routes($uuid), 3) as [$method, $path, $body]) {
            self::assertError($this->call($method, self::API . $path, 'bea-read', 'personal', $body, ['Idempotency-Key' => 'k']), 403, 'insufficient_scope');
        }
        $ticket = $this->conversation($uuid);
        self::assertSame([SupportStatus::Open, null, 'billing'], [$ticket->getSupportStatus(), $ticket->getAssignee(), $ticket->getTicketTopic()]);
        // Ana's own requester routes stay hers; the agent's routes never act on her own ticket for her.
        self::assertSame(200, $this->call('GET', self::API . '/support/tickets', 'ana')->getStatusCode());
    }

    public function testOnlyTicketsTheContextShows(): void
    {
        $acme                          = $this->ticket($this->ana, 'billing', 'Acme invoice');
        $personal                      = $this->ticket($this->carla, 'incident', 'Mine');
        $this->contexts()->onlyIn      = [$acme => 'org:acme'];
        $this->contexts()->acmeMembers = [$this->bea->getChatPublicId() => true, $this->ana->getChatPublicId() => true];

        $inbox = $this->ok('GET', self::API . '/support/inbox', 'bea');
        self::assertSame([$personal], array_column(array_column($inbox['tickets'], 'conversation'), 'uuid'), 'a ticket of another context is not listed');
        self::assertSame([1, 0, 1], [$inbox['counts']['open'], array_column($inbox['counts']['topics'], 'count', 'key')['billing'], array_column($inbox['counts']['topics'], 'count', 'key')['incident']], 'nor counted');
        $this->denied = [];
        foreach ($this->routes($acme) as [$method, $path, $body]) {
            if ($path === '/support/agents' || $path === '/support/inbox') {
                continue;
            }
            self::assertError($this->call($method, self::API . $path, 'bea', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertCount(4, $this->denied, 'audited');
        self::assertSame(SupportStatus::Open, $this->conversation($acme)->getSupportStatus());

        // In its own context the agent sees and changes it.
        $acmeInbox = $this->ok('GET', self::API . '/support/inbox', 'bea', 'org:acme');
        self::assertEqualsCanonicalizing([$acme, $personal], array_column(array_column($acmeInbox['tickets'], 'conversation'), 'uuid'));
        // A key is scoped to the context: the same key in another context is another request.
        $first = $this->call('POST', self::API . '/support/inbox/' . $personal . '/status', 'bea', 'org:acme', '{"status":"closed"}', ['Idempotency-Key' => 'k']);
        $again = $this->call('POST', self::API . '/support/inbox/' . $personal . '/status', 'bea', 'personal', '{"status":"closed"}', ['Idempotency-Key' => 'k']);
        self::assertSame([[true, false], [false, false]], [[self::decode($first)['changed'], self::decode($first)['replayed']], [self::decode($again)['changed'], self::decode($again)['replayed']]]);
        $this->contexts()->onlyIn[$personal] = 'personal';
        self::assertSame([$acme], array_column(array_column($this->ok('GET', self::API . '/support/inbox', 'bea', 'org:acme')['tickets'], 'conversation'), 'uuid'));
        $other                            = $this->ticket($this->ana, 'how_to', 'Personal question');
        $this->contexts()->onlyIn[$other] = 'personal';
        self::assertSame([], $this->ok('GET', self::API . '/support/inbox/' . $acme, 'bea', 'org:acme')['otherTickets'], 'the requester\'s tickets of another context are not shown');
        $closed = $this->call('POST', self::API . '/support/inbox/' . $acme . '/status', 'bea', 'org:acme', '{"status":"closed"}', ['Idempotency-Key' => 'k2']);
        self::assertSame([200, true], [$closed->getStatusCode(), self::decode($closed)['changed']], (string) $closed->getContent());
    }

    /**
     * Audit ZOZ-M1 (probes P1, P3), `client_api.agent_tickets_need_support` off (the 2.x default): `chat:support` gates
     * the inbox routes only; an agent's chatting token keeps the web's access to tickets on the general routes.
     */
    public function testChatSupportGatesOnlyTheInboxWithTheSwitchOff(): void
    {
        $uuid = $this->ticket($this->carla, 'billing', 'Help');
        self::assertError($this->call('GET', self::API . '/support/inbox', 'bea-chat'), 403, 'insufficient_scope');
        self::assertContains($uuid, array_column($this->ok('GET', self::API . '/conversations', 'bea-chat')['conversations'], 'uuid'));
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $uuid . '/messages', 'bea-chat')->getStatusCode());
        self::assertSame(201, $this->call('POST', self::API . '/conversations/' . $uuid . '/messages', 'bea-chat', 'personal', '{"text":"An agent answers"}', ['Idempotency-Key' => 'k-p3'])->getStatusCode());
    }

    /** Audit ZOZ-I6: the role is checked on every request; a live token of a former agent gets the audited 404. */
    public function testAnAgentWhoseRoleIsWithdrawn(): void
    {
        $uuid = $this->ticket($this->ana, 'billing', 'Help');
        self::assertCount(1, $this->ok('GET', self::API . '/support/inbox', 'bea')['tickets']);
        $this->get(TestAccessPolicy::class)->notAgents = [$this->bea->getChatPublicId() => true];
        $this->denied                                  = [];
        foreach ($this->routes($uuid) as [$method, $path, $body]) {
            self::assertError($this->call($method, self::API . $path, 'bea', 'personal', $body, ['Idempotency-Key' => 'k-gone']), 404, 'not_found');
        }
        self::assertCount(6, $this->denied, 'audited');
        self::assertFalse($this->ok('GET', self::API . '/me', 'bea')['features']['supportInbox']);
        self::assertSame(SupportStatus::Open, $this->conversation($uuid)->getSupportStatus());
    }

    /**
     * Audit ZOZ-L1 (probe P4): a context's tickets are found behind newer tickets of other contexts; `capped` counts only
     * tickets the context shows.
     */
    public function testAContextsTicketsBehindOtherContexts(): void
    {
        $acme                          = $this->ticket($this->ana, 'billing', 'Acme invoice');
        $this->contexts()->onlyIn      = [$acme => 'org:acme'];
        $this->contexts()->acmeMembers = [$this->bea->getChatPublicId() => true, $this->ana->getChatPublicId() => true];
        for ($i = 0; $i < ChatClientSupportAgentController::SCAN + 1; ++$i) {
            $this->contexts()->onlyIn[$this->ticket($this->carla, 'incident', 'Busy ' . $i)] = 'personal';
        }

        $inbox = $this->ok('GET', self::API . '/support/inbox', 'bea', 'org:acme');
        self::assertSame([$acme], array_column(array_column($inbox['tickets'], 'conversation'), 'uuid'), 'found behind 201 newer tickets of another context');
        self::assertSame([false, 1, false], [$inbox['capped'], $inbox['counts']['open'], $inbox['counts']['capped']], 'nothing counts the other context');
        self::assertSame([$acme], array_column(array_column($this->ok('GET', self::API . '/support/inbox?q=ana', 'bea', 'org:acme')['tickets'], 'conversation'), 'uuid'));
        $second                            = $this->ticket($this->ana, 'how_to', 'Acme again');
        $this->contexts()->onlyIn[$second] = 'org:acme';
        $page                              = $this->ok('GET', self::API . '/support/inbox?limit=1', 'bea', 'org:acme');
        self::assertSame([[$second], true], [array_column(array_column($page['tickets'], 'conversation'), 'uuid'), $page['capped']], 'more tickets of the context than the page');
        self::assertSame([false, 2], [$this->ok('GET', self::API . '/support/inbox?limit=2', 'bea', 'org:acme')['capped'], $this->ok('GET', self::API . '/support/inbox', 'bea', 'org:acme')['counts']['open']]);
    }

    /**
     * Every inbox route for one ticket: the three reads, then the three changes.
     *
     * @return list<array{string, string, string|null}>
     */
    private function routes(string $uuid): array
    {
        return [
            ['GET', '/support/inbox', null],
            ['GET', '/support/inbox/' . $uuid, null],
            ['GET', '/support/agents', null],
            ['POST', '/support/inbox/' . $uuid . '/status', '{"status":"closed"}'],
            ['POST', '/support/inbox/' . $uuid . '/assign', '{"assignee":null}'],
            ['POST', '/support/inbox/' . $uuid . '/topic', '{"topic":"incident"}'],
        ];
    }

    /** A ticket of the requester with the topic and one message; its uuid. */
    private function ticket(TestUser $requester, string $topic, string $text): string
    {
        $tickets = $this->tickets();
        $ticket  = $tickets->open($requester);
        if (!$ticket->isSupportDraft()) {
            // A second ticket of the person: a draft of its own (open() answers the active ticket).
            $ticket = ChatConversation::support($requester);
            $this->em->persist($ticket);
            $this->em->flush();
        }
        $tickets->chooseTopic($requester, $ticket, $topic);
        $this->get(ChatService::class)->send($requester, $ticket, $text);

        return $ticket->getUuid();
    }

    private function tickets(): ChatSupportTickets
    {
        return $this->get(ChatSupportTickets::class);
    }

    private function conversation(string $uuid): ChatConversation
    {
        $this->em->clear();

        return $this->get(ChatConversationRepository::class)->findOneByUuid($uuid) ?? self::fail('conversation ' . $uuid);
    }

    /**
     * @return list<string> The bot lines of the ticket whose key starts with the prefix, in order
     */
    private function botLines(string $uuid, string $prefix): array
    {
        $lines = [];
        foreach ($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $this->conversation($uuid)], ['id' => 'ASC']) as $message) {
            if (str_starts_with($message->getBody(), $prefix) && $message->getBody() !== 'support.bot.ticket_opened') {
                $lines[] = $message->getBody();
            }
        }

        return $lines;
    }

    /** The first ticket event recorded since the last reset. */
    private function firstTicketEvent(): ?object
    {
        return $this->ticketEvents[0] ?? null;
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        return array_map(static fn (object $event): string => $event::class, $this->ticketEvents);
    }

    /**
     * @return list<array{string, string, bool}>
     */
    private function writeEvents(): array
    {
        return array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->conversationUuid, $event->replayed], $this->writes);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(string $uri, string $token, string $key, array $body): Response
    {
        return $this->call('POST', $uri, $token, 'personal', json_encode($body === [] ? (object) [] : $body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }
}
