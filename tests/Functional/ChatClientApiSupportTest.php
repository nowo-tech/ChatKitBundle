<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ConversationKind;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Event\SupportTicketCreatedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketReopenedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketStatusChangedEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_intersect_key;
use function array_map;
use function array_values;
use function assert;
use function count;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.36 (spec 021): the person's own support tickets through the client API — open support, the topics, the person's
 * tickets, the draft's topic, continue and reopen, with the dock's rules, keys and replays, the request's context, and
 * never another person's ticket (an agent's token included).
 */
final class ChatClientApiSupportTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $agent;

    /** @var list<ChatClientApiWriteEvent> */
    private array $writes = [];

    /** @var list<object> */
    private array $ticketEvents = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'support' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana   = $this->user('Ana');
        $this->agent = $this->user('Agent Bea');
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('agent', $this->agent, self::RW, null, 'tok-agent');
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->writes[] = $event;
        });
        foreach ([SupportTicketCreatedEvent::class, SupportTicketStatusChangedEvent::class, SupportTicketReopenedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event): void {
                $this->ticketEvents[] = $event;
            });
        }
    }

    public function testMeAdvertisesSupport(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertSame([true, true], [$me['features']['support'], $me['features']['supportWrite']]);
        self::assertSame([10, 500, 120, 64], [$me['limits']['supportTicketsMax'], $me['limits']['supportContextUrlMaxLength'], $me['limits']['supportContextLabelMaxLength'], $me['limits']['supportTopicKeyMaxLength']]);
        $read = $this->ok('GET', self::API . '/me', 'ana-read')['features'];
        self::assertSame([true, false], [$read['support'], $read['supportWrite']], 'a token without chat:write reads only');
    }

    public function testTheRequestersFlowFollowsTheDock(): void
    {
        $topics = $this->ok('GET', self::API . '/support/topics', 'ana');
        self::assertSame(['incident', 'billing', 'how_to', 'account', 'other'], array_column($topics['topics'], 'key'));
        self::assertSame(7, $topics['resumeAfterDays']);
        self::assertSame(['tickets' => []], $this->ok('GET', self::API . '/support/tickets', 'ana'));

        // Open support: the intake draft, created once per key.
        self::assertError($this->call('POST', self::API . '/support', 'ana', 'personal', '{}'), 400, 'idempotency_key_required');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'bad key', []), 400, 'idempotency_key_invalid');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'o1', ['context' => 'billing']), 422, 'invalid_page_context');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'o1', ['context' => ['url' => 5]]), 422, 'invalid_page_context');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'o1', ['context' => ['path' => '/x']]), 422, 'invalid_page_context');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'o1', ['topic' => 'billing']), 422, 'unsupported_field');
        self::assertError($this->call('POST', self::API . '/support', 'ana', 'personal', '[1]', ['Idempotency-Key' => 'o1']), 400, 'invalid_json');
        self::assertError($this->call('POST', self::API . '/support', 'ana', 'personal', str_repeat(' ', 4097), ['Idempotency-Key' => 'o1']), 400, 'invalid_json');
        $opened = $this->write('POST', self::API . '/support', 'ana', 'o1', ['context' => ['url' => '/billing', 'label' => 'Billing']]);
        self::assertSame(Response::HTTP_CREATED, $opened->getStatusCode(), (string) $opened->getContent());
        $body  = self::decode($opened);
        $draft = $body['conversation']['uuid'];
        self::assertSame(['support', null, false], [$body['conversation']['kind'], $body['conversation']['ticket']['number'], $body['replayed']]);
        self::assertSame(['topic', null, [], 7], [$body['intake']['prompt'], $body['intake']['resume'], $body['intake']['tickets'], $body['intake']['resumeAfterDays']]);
        self::assertCount(5, $body['intake']['topics']);
        self::assertSame(['url' => '/billing', 'label' => 'Billing'], $this->conversation($draft)->getSupportContext());
        $replay = $this->write('POST', self::API . '/support', 'ana', 'o1', ['context' => ['url' => '/billing', 'label' => 'Billing']]);
        self::assertSame([200, $draft, true], [$replay->getStatusCode(), self::decode($replay)['conversation']['uuid'], self::decode($replay)['replayed']]);
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'o1', []), 422, 'idempotency_mismatch');
        $again = $this->write('POST', self::API . '/support', 'ana', 'o2', []);
        self::assertSame([200, $draft, false], [$again->getStatusCode(), self::decode($again)['conversation']['uuid'], self::decode($again)['replayed']], 'the same draft');
        self::assertSame(['url' => '/billing', 'label' => 'Billing'], $this->conversation($draft)->getSupportContext(), 'no context keeps the stored one');

        // Choose the topic: the dock's ticket opening, once per key.
        $topic = self::API . '/support/' . $draft . '/topic';
        self::assertError($this->write('POST', $topic, 'ana', 't1', []), 422, 'topic');
        self::assertError($this->write('POST', $topic, 'ana', 't1', ['topic' => 'nope']), 422, 'topic');
        self::assertError($this->write('POST', $topic, 'ana', 't1', ['topic' => str_repeat('a', 65)]), 422, 'topic');
        $this->writes = [];
        $chosen       = $this->write('POST', $topic, 'ana', 't1', ['topic' => 'billing']);
        self::assertSame(200, $chosen->getStatusCode(), (string) $chosen->getContent());
        $chosenBody = self::decode($chosen);
        self::assertSame(['SUP-000001', 'Billing', 'open', false], [$chosenBody['conversation']['ticket']['number'], $chosenBody['conversation']['ticket']['topicLabel'], $chosenBody['conversation']['ticket']['status'], $chosenBody['replayed']]);
        self::assertCount(2, $chosenBody['messages'], 'the "ticket opened" line and the topic\'s automatic reply');
        self::assertSame([SupportTicketCreatedEvent::class], array_map(static fn (object $event): string => $event::class, $this->ticketEvents));
        self::assertSame([[ChatClientApiWriteEvent::SUPPORT_TOPIC, $draft, false]], $this->writeEvents());
        $replayed = self::decode($this->write('POST', $topic, 'ana', 't1', ['topic' => 'billing']));
        self::assertSame([true, array_column($chosenBody['messages'], 'uuid')], [$replayed['replayed'], array_column($replayed['messages'], 'uuid')]);
        self::assertCount(1, $this->ticketEvents, 'a replay opens nothing');
        self::assertError($this->write('POST', $topic, 'ana', 't1', ['topic' => 'incident']), 422, 'idempotency_mismatch');
        self::assertError($this->write('POST', $topic, 'ana', 't2', ['topic' => 'incident']), 404, 'not_found');
        self::assertSame(2, $this->lines($draft), 'a ticket\'s topic is the agents\'');

        // The person's tickets; reopen is only for a waiting or resolved ticket.
        $tickets = $this->ok('GET', self::API . '/support/tickets', 'ana')['tickets'];
        self::assertSame([['SUP-000001', 'billing', 'open', false, false]], array_map(static fn (array $row): array => [$row['number'], $row['topic'], $row['status'], $row['readOnly'], $row['canReopen']], $tickets));
        $status = self::API . '/support/' . $draft . '/status';
        self::assertError($this->write('POST', $status, 'ana', 's1', ['status' => 'closed']), 422, 'status');
        self::assertError($this->write('POST', $status, 'ana', 's1', []), 422, 'status');
        self::assertError($this->write('POST', $status, 'ana', 's1', ['status' => 'open', 'note' => 'x']), 422, 'unsupported_field');
        self::assertSame([false, false], array_values(array_intersect_key(self::decode($this->write('POST', $status, 'ana', 's1', ['status' => 'open'])), ['changed' => 0, 'replayed' => 0])));

        $tickets = $this->get(ChatSupportTickets::class);
        $tickets->changeStatus($this->agent, $this->conversation($draft), SupportStatus::Resolved, true);
        self::assertTrue($this->ok('GET', self::API . '/support/tickets', 'ana')['tickets'][0]['canReopen']);
        self::assertFalse($this->ok('GET', self::API . '/support/tickets', 'ana-read')['tickets'][0]['canReopen']);
        $this->ticketEvents = [];
        $reopened           = self::decode($this->write('POST', $status, 'ana', 's2', ['status' => 'open']));
        self::assertSame([true, false, 'open'], [$reopened['changed'], $reopened['replayed'], $reopened['conversation']['ticket']['status']]);
        self::assertSame([SupportTicketStatusChangedEvent::class, SupportTicketReopenedEvent::class], array_map(static fn (object $event): string => $event::class, $this->ticketEvents));
        self::assertSame([true, true], [self::decode($this->write('POST', $status, 'ana', 's2', ['status' => 'open']))['changed'], self::decode($this->write('POST', $status, 'ana', 's2', ['status' => 'open']))['replayed']]);

        // Resolved again: opening support asks "continue or new?"; continuing moves the draft's messages in.
        $tickets->changeStatus($this->agent, $this->conversation($draft), SupportStatus::Resolved, true);
        $intake = $this->write('POST', self::API . '/support', 'ana', 'o3', []);
        self::assertSame(Response::HTTP_CREATED, $intake->getStatusCode());
        $intakeBody = self::decode($intake);
        $second     = $intakeBody['conversation']['uuid'];
        self::assertSame(['resume', $draft], [$intakeBody['intake']['prompt'], $intakeBody['intake']['resume']['uuid']]);
        $this->get(ChatService::class)->send($this->ana, $this->conversation($second), 'Still wrong');
        $resume = self::API . '/support/' . $draft . '/resume';
        self::assertError($this->write('POST', $resume, 'ana', 'r1', ['draftUuid' => 'x']), 422, 'invalid_draft');
        self::assertError($this->write('POST', self::API . '/support/' . $second . '/resume', 'ana', 'r1', []), 404, 'not_found');
        $resumed = self::decode($this->write('POST', $resume, 'ana', 'r1', ['draftUuid' => $second]));
        self::assertSame(['open', false], [$resumed['conversation']['ticket']['status'], $resumed['replayed']]);
        self::assertSame(0, $this->lines($second), 'the draft\'s message moved into the ticket');
        self::assertTrue(self::decode($this->write('POST', $resume, 'ana', 'r1', ['draftUuid' => $second]))['replayed']);

        // Closed by an agent: read-only for the requester.
        $tickets->changeStatus($this->agent, $this->conversation($draft), SupportStatus::Closed, true);
        self::assertError($this->write('POST', $status, 'ana', 's3', ['status' => 'open']), 422, 'read_only');
        self::assertError($this->write('POST', $resume, 'ana', 'r2', []), 422, 'read_only');
        self::assertSame(SupportStatus::Closed, $this->conversation($draft)->getSupportStatus());
        self::assertSame([[true, false]], array_map(static fn (array $row): array => [$row['readOnly'], $row['canReopen']], $this->ok('GET', self::API . '/support/tickets', 'ana')['tickets']));
    }

    public function testAResolvedTicketTurnsReadOnlyAfterTheThreshold(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($this->ana);
        $tickets->chooseTopic($this->ana, $ticket, 'incident');
        $ticket->changeSupportStatus(SupportStatus::Resolved, $this->agent, new DateTimeImmutable('-31 days'));
        $this->em->flush();
        self::assertError($this->write('POST', self::API . '/support/' . $ticket->getUuid() . '/status', 'ana', 'k', ['status' => 'open']), 422, 'read_only');
        $opened = self::decode($this->write('POST', self::API . '/support', 'ana', 'o', []));
        self::assertSame(['topic', null], [$opened['intake']['prompt'], $opened['intake']['resume']], 'a read-only ticket is not offered');
    }

    public function testOnlyThePersonsOwnTicketsEvenForAnAgent(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $draft   = $tickets->open($this->ana);
        $ticket  = $tickets->open($this->user('Carla'));
        $tickets->chooseTopic($this->ana, $draft, 'billing');
        $carla = $ticket->getSupportOwner();
        self::assertNotNull($carla);
        $tickets->chooseTopic($carla, $ticket, 'incident');
        $tickets->changeStatus($this->agent, $ticket, SupportStatus::Resolved, true);
        $other = $tickets->open($carla);

        self::assertSame(['tickets' => []], $this->ok('GET', self::API . '/support/tickets', 'agent'), 'an agent lists only the tickets they opened');
        $this->denied = [];
        foreach ([
            ['/support/' . $draft->getUuid() . '/status', ['status' => 'open']],
            ['/support/' . $ticket->getUuid() . '/status', ['status' => 'open']],
            ['/support/' . $ticket->getUuid() . '/resume', []],
            ['/support/' . $other->getUuid() . '/topic', ['topic' => 'billing']],
            ['/support/00000000-0000-4000-8000-000000000000/status', ['status' => 'open']],
        ] as [$path, $body]) {
            self::assertError($this->write('POST', self::API . $path, 'agent', 'k-' . count($this->denied), $body), 404, 'not_found');
        }
        self::assertSame(['not_found', 'not_found', 'not_found', 'not_found', 'not_found'], array_map(static fn (ChatClientApiDeniedEvent $event): string => $event->reason, $this->denied), 'audited');
        self::assertSame(SupportStatus::Resolved, $this->conversation($ticket->getUuid())->getSupportStatus());
        self::assertTrue($this->conversation($other->getUuid())->isSupportDraft());
        // Ana's resume with Carla's draft: ignored (the dock's rule), Carla's draft keeps its state.
        self::assertSame(200, $this->write('POST', self::API . '/support/' . $draft->getUuid() . '/resume', 'ana', 'r', ['draftUuid' => $other->getUuid()])->getStatusCode());
        self::assertTrue($this->conversation($other->getUuid())->isSupportDraft());
        // The agent opening support gets their own draft, never another person's ticket.
        $mine = self::decode($this->write('POST', self::API . '/support', 'agent', 'a', []))['conversation']['uuid'];
        self::assertNotContains($mine, [$draft->getUuid(), $ticket->getUuid(), $other->getUuid()]);
    }

    public function testTheRequestsContextAndTheScope(): void
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($this->ana);
        $tickets->chooseTopic($this->ana, $ticket, 'billing');
        self::assertCount(1, $this->ok('GET', self::API . '/support/tickets', 'ana')['tickets']);

        // The host's context policy leaves the ticket out: not listed, not reachable, not opened.
        $this->contexts()->hidden = [$ticket->getUuid()];
        self::assertSame(['tickets' => []], $this->ok('GET', self::API . '/support/tickets', 'ana'));
        self::assertError($this->write('POST', self::API . '/support/' . $ticket->getUuid() . '/status', 'ana', 'k', ['status' => 'open']), 404, 'not_found');
        self::assertError($this->write('POST', self::API . '/support', 'ana', 'k', []), 404, 'not_found');
        self::assertCount(1, $this->get(ChatConversationRepository::class)->findBy(['kind' => ConversationKind::Support]), 'nothing was created');
        $this->contexts()->hidden = [];

        // A token without chat:write reads, but never writes.
        self::assertCount(1, $this->ok('GET', self::API . '/support/tickets', 'ana-read')['tickets']);
        self::assertError($this->write('POST', self::API . '/support', 'ana-read', 'k', []), 403, 'insufficient_scope');
        self::assertError($this->write('POST', self::API . '/support/' . $ticket->getUuid() . '/status', 'ana-read', 'k', ['status' => 'open']), 403, 'insufficient_scope');
        // A key is scoped to the context: the same key in another context is a new request.
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $tickets->changeStatus($this->agent, $ticket, SupportStatus::Resolved, true);
        $personal = $this->call('POST', self::API . '/support/' . $ticket->getUuid() . '/status', 'ana', 'personal', '{"status":"open"}', ['Idempotency-Key' => 'same']);
        $acme     = $this->call('POST', self::API . '/support/' . $ticket->getUuid() . '/status', 'ana', 'org:acme', '{"status":"open"}', ['Idempotency-Key' => 'same']);
        self::assertSame([[true, false], [false, false]], [[self::decode($personal)['changed'], self::decode($personal)['replayed']], [self::decode($acme)['changed'], self::decode($acme)['replayed']]]);
    }

    private function conversation(string $uuid): ChatConversation
    {
        $this->em->clear();

        return $this->get(ChatConversationRepository::class)->findOneByUuid($uuid) ?? self::fail('conversation ' . $uuid);
    }

    private function lines(string $uuid): int
    {
        return count($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $this->conversation($uuid)]));
    }

    /**
     * @return list<array{string, string, bool}>
     */
    private function writeEvents(): array
    {
        return array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->conversationUuid, $event->replayed], $this->writes);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function write(string $method, string $uri, string $token, string $key, ?array $body): Response
    {
        return $this->call($method, $uri, $token, 'personal', $body === null ? null : json_encode($body === [] ? (object) [] : $body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }
}
