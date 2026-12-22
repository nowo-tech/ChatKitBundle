<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Event\ChatMessageForwardedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageForwardingEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatForwarder;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestContextDirectory;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33 (spec 018): forward through the client API — the picker and the forward — with the dock's forwarder and rules
 * for the token's person, and the request's context enforced on the source and on every target; every refusal path
 * (unknown, foreign, out of context, lost access, the dock's refusals, scopes, keys, caps) and the races re-checked under
 * the locks.
 */
final class ChatClientApiForwardTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    private TestUser $bruno;

    private ChatConversation $dm;

    private ChatConversation $withBea;

    /** @var list<object> */
    private array $events = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000, 'contacts_per_person_per_minute' => 100_000]],
            'limits'       => ['send_per_minute' => 1000],
            'message_menu' => ['forward' => ['enabled' => true, 'max_targets' => 3]],
        ]);
    }

    protected function contextDirectory(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana     = $this->user('Ana');
        $this->luis    = $this->user('Luis');
        $this->bea     = $this->user('Bea');
        $this->bruno   = $this->user('Bruno');
        $chat          = $this->get(ChatService::class);
        $this->dm      = $chat->openDirect($this->ana, $this->luis);
        $this->withBea = $chat->openDirect($this->ana, $this->bea);
        $chat->send($this->bea, $this->withBea, 'hi Ana');
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('luis', $this->luis, self::RW, null, 'tok-luis');
        $this->tokens()->grant('bea', $this->bea, self::RW, null, 'tok-bea');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->luis->getChatPublicId() => true];
        // Bea and Bruno are people of Ana's personal context only.
        $this->get(TestContextDirectory::class)->members = [
            'personal' => [$this->ana->getChatPublicId(), $this->luis->getChatPublicId(), $this->bea->getChatPublicId(), $this->bruno->getChatPublicId()],
            'org:acme' => [$this->ana->getChatPublicId(), $this->luis->getChatPublicId()],
        ];
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        foreach ([ChatClientApiWriteEvent::class, ChatMessageForwardedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testMeAdvertisesForwardToATokenThatMayWrite(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertTrue($me['features']['forward']);
        self::assertSame(3, $me['limits']['forwardMaxTargets']);
        $me = $this->ok('GET', self::API . '/me', 'ana-read');
        self::assertFalse($me['features']['forward']);
        self::assertArrayNotHasKey('forwardMaxTargets', $me['limits']);
        // The picker is offered with the flag only.
        self::assertError($this->call('GET', self::API . '/forward-targets', 'ana-read'), 404, 'not_found');
    }

    public function testTheTargetsFollowTheContextAndTheDocksRule(): void
    {
        $chat     = $this->get(ChatService::class);
        $stranger = $this->user('Stranger Sam');
        $blocked  = $chat->openDirect($this->ana, $stranger);
        $chat->send($stranger, $blocked, 'hello');
        [$acme] = $this->acme();

        // A direct conversation without a message is in nobody's list (as the conversation list): its person is offered
        // with a query instead, and the forward finds the conversation.
        self::assertNotContains($this->dm->getUuid(), $this->targets('personal'));
        $rows = $this->ok('GET', self::API . '/forward-targets?q=lui', 'ana')['targets'];
        self::assertSame([[null, $this->luis->getChatPublicId()]], array_map(static fn (array $row): array => [$row['conversationUuid'], $row['contactUuid']], $rows));
        $chat->send($this->luis, $this->dm, 'hello');

        $personal = $this->targets('personal');
        self::assertContains($this->dm->getUuid(), $personal);
        self::assertContains($this->withBea->getUuid(), $personal);
        // A conversation where Ana may not write, and a channel of another context, are never offered.
        self::assertNotContains($blocked->getUuid(), $personal);
        self::assertNotContains($acme->getUuid(), $personal);
        self::assertContains($acme->getUuid(), $this->targets('org:acme'));

        // With a query: the title, then people of this context without a conversation yet.
        $rows = $this->ok('GET', self::API . '/forward-targets?q=BE', 'ana')['targets'];
        self::assertSame([[$this->withBea->getUuid(), null, 'direct', 'Bea']], array_map(static fn (array $row): array => [$row['conversationUuid'], $row['contactUuid'], $row['kind'], $row['title']], $rows));
        $rows = $this->ok('GET', self::API . '/forward-targets?q=bru', 'ana')['targets'];
        self::assertSame([[null, $this->bruno->getChatPublicId(), 'direct', 'Bruno']], array_map(static fn (array $row): array => [$row['conversationUuid'], $row['contactUuid'], $row['kind'], $row['title']], $rows));
        self::assertSame('B', $rows[0]['initials']);
        // Bruno is no person of Acme: not offered there.
        self::assertSame([], $this->ok('GET', self::API . '/forward-targets?q=bru', 'ana', 'org:acme')['targets']);
        // A person Ana may not write to is not offered either.
        $this->get(TestContextDirectory::class)->members['personal'][] = $this->user('Stranger Sol')->getChatPublicId();
        self::assertSame([], $this->ok('GET', self::API . '/forward-targets?q=sol', 'ana')['targets']);
        // A conversation hidden by the context is gone from the picker.
        $this->contexts()->hidden[] = $this->withBea->getUuid();
        self::assertNotContains($this->withBea->getUuid(), $this->targets('personal'));
    }

    public function testAForwardWritesEveryTargetInOneUnitAndReplays(): void
    {
        $chat   = $this->get(ChatService::class);
        $source = $chat->send($this->luis, $this->dm, 'see @[Ana](' . $this->ana->getChatPublicId() . ') and @channel');
        $before = $this->messageCount();
        $body   = ['targets' => [['conversationUuid' => $this->withBea->getUuid()], ['contactUuid' => $this->bruno->getChatPublicId()], ['conversationUuid' => $this->withBea->getUuid()]], 'comment' => 'FYI'];

        $response = $this->forward($source, 'ana', 'fw-1', $body);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        $done = self::decode($response);
        self::assertFalse($done['replayed']);
        // The same target twice is forwarded once; Bruno's direct conversation was opened for the forward.
        self::assertCount(2, $done['messages']);
        $bruno = $chat->openDirect($this->ana, $this->bruno);
        self::assertSame([$this->withBea->getUuid(), $bruno->getUuid()], array_column(array_column($done['messages'], 'conversation'), 'uuid'));
        self::assertSame(['uuid' => $this->withBea->getUuid(), 'kind' => 'direct', 'title' => 'Bea'], $done['messages'][0]['conversation']);
        $copy = $done['messages'][0]['message'];
        self::assertSame(['from' => 'direct', 'label' => null], $copy['forwarded']);
        self::assertSame($before + 4, $this->messageCount(), 'a comment and a copy per target');
        $stored = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $copy['uuid']]);
        self::assertInstanceOf(ChatMessage::class, $stored);
        // Nobody is mentioned again.
        self::assertStringContainsString('see @Ana and @channel', $stored->getBody());
        self::assertSame($source->getId(), $stored->getForwardedFrom()?->getId());
        $comment = $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $this->withBea, 'body' => 'FYI']);
        self::assertInstanceOf(ChatMessage::class, $comment);
        self::assertFalse($comment->isForwarded());
        // One write event per copy (the target and the copy), and the dock's forwarded events.
        $writes = $this->writes();
        self::assertSame([[ChatClientApiWriteEvent::FORWARD, $this->withBea->getUuid(), $copy['uuid'], false, 'personal'], [ChatClientApiWriteEvent::FORWARD, $bruno->getUuid(), $done['messages'][1]['message']['uuid'], false, 'personal']], array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->conversationUuid, $event->messageUuid, $event->replayed, $event->contextKey], $writes));
        self::assertCount(2, $this->forwardedEvents());

        // A retry with the same key and body: the same copies, nothing new, no second forwarded event.
        $this->events = [];
        $again        = $this->forward($source, 'ana', 'fw-1', $body);
        self::assertSame(Response::HTTP_OK, $again->getStatusCode(), (string) $again->getContent());
        $again = self::decode($again);
        self::assertTrue($again['replayed']);
        self::assertSame(array_column(array_column($done['messages'], 'message'), 'uuid'), array_column(array_column($again['messages'], 'message'), 'uuid'));
        self::assertSame($before + 4, $this->messageCount());
        self::assertSame([true, true], array_map(static fn (ChatClientApiWriteEvent $event): bool => $event->replayed, $this->writes()));
        self::assertSame([], $this->forwardedEvents());
        // The same key for another body: 422.
        self::assertError($this->forward($source, 'ana', 'fw-1', ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 422, 'idempotency_mismatch');
        // The same key in another context is another key (scoped to the token, the context and the source).
        self::assertSame(Response::HTTP_CREATED, $this->forward($source, 'ana', 'fw-1', ['targets' => [['conversationUuid' => $this->dm->getUuid()]]], 'org:acme')->getStatusCode());
        // The dock never takes the client's stored keys.
        self::assertCount(0, array_filter($this->em->getRepository(ChatIdempotencyKey::class)->findAll(), static fn (ChatIdempotencyKey $key): bool => $key->getKey() === 'fw-1'));
    }

    public function testCrossContextSourcesAndTargetsAreOneAuditedNotFound(): void
    {
        $chat            = $this->get(ChatService::class);
        $source          = $chat->send($this->luis, $this->dm, 'news');
        [$acme, $inAcme] = $this->acme();
        $foreign         = $chat->openDirect($this->luis, $this->bea);
        $before          = $this->messageCount();
        $denied          = count($this->denied);
        $cases           = [
            // A source of another context, and a target of another context.
            [$inAcme, 'personal', [['conversationUuid' => $this->dm->getUuid()]]],
            [$source, 'personal', [['conversationUuid' => $acme->getUuid()]]],
            // A conversation of other people, unknown ids, a person of another context, an unknown person.
            [$source, 'personal', [['conversationUuid' => $foreign->getUuid()]]],
            [$source, 'personal', [['conversationUuid' => '00000000-0000-4000-8000-000000000000']]],
            [$source, 'org:acme', [['contactUuid' => $this->bruno->getChatPublicId()]]],
            [$source, 'personal', [['contactUuid' => 'nobody']]],
            [$source, 'personal', [['contactUuid' => $this->ana->getChatPublicId()]]],
            // One good target does not carry a bad one.
            [$source, 'personal', [['conversationUuid' => $this->withBea->getUuid()], ['conversationUuid' => $acme->getUuid()]]],
        ];
        foreach ($cases as $index => [$message, $context, $targets]) {
            self::assertError($this->forward($message, 'ana', 'x-' . $index, ['targets' => $targets], $context), 404, 'not_found');
        }
        // A source of another conversation under this conversation's uuid, and Bea (not in the conversation).
        self::assertError($this->call('POST', self::API . '/conversations/' . $this->dm->getUuid() . '/messages/' . $inAcme->getUuid() . '/forward', 'ana', 'org:acme', $this->json(['targets' => [['conversationUuid' => $acme->getUuid()]]]), ['Idempotency-Key' => 'x-a']), 404, 'not_found');
        self::assertError($this->forward($source, 'bea', 'x-b', ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 404, 'not_found');
        // Lost access: the source's or a target's conversation hidden by the context now.
        $this->contexts()->hidden = [$this->dm->getUuid()];
        self::assertError($this->forward($source, 'ana', 'x-c', ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 404, 'not_found');
        $this->contexts()->hidden = [$this->withBea->getUuid()];
        self::assertError($this->forward($source, 'ana', 'x-d', ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 404, 'not_found');
        self::assertSame(count($cases) + 4, count($this->denied) - $denied);
        self::assertSame($before, $this->messageCount(), 'nothing was written');
        self::assertSame([], $this->writes());
        // In Acme's context the same forward goes through.
        $this->contexts()->hidden = [];
        self::assertSame(Response::HTTP_CREATED, $this->forward($inAcme, 'ana', 'x-e', ['targets' => [['conversationUuid' => $this->dm->getUuid()]]], 'org:acme')->getStatusCode());
    }

    /**
     * Audit ZOV-I3: a person whose existing direct conversation with the caller is outside the request's context is no
     * target there (the `POST direct` rule), even when the context's directory lists them: the audited 404.
     */
    public function testAPersonWhoseConversationIsOutsideTheContextIsUnknown(): void
    {
        $source                     = $this->get(ChatService::class)->send($this->luis, $this->dm, 'news');
        $this->contexts()->hidden[] = $this->withBea->getUuid();
        $before                     = $this->messageCount();
        self::assertError($this->forward($source, 'ana', 'h-1', ['targets' => [['contactUuid' => $this->bea->getChatPublicId()]]]), 404, 'not_found');
        self::assertSame($before, $this->messageCount());
        self::assertNotContains($this->bea->getChatPublicId(), array_column($this->ok('GET', self::API . '/forward-targets?q=bea', 'ana')['targets'], 'contactUuid'));
    }

    public function testTheDocksRefusals(): void
    {
        $chat     = $this->get(ChatService::class);
        $source   = $chat->send($this->luis, $this->dm, 'news');
        $stranger = $this->user('Stranger Sam');
        $blocked  = $chat->openDirect($this->ana, $stranger);
        $ticket   = $chat->openSupport($this->luis);
        $before   = $this->messageCount();
        // A target where Ana may not write refuses the whole forward, with its index.
        self::assertError($this->forward($source, 'ana', 'r-1', ['targets' => [['conversationUuid' => $this->withBea->getUuid()], ['conversationUuid' => $blocked->getUuid()]]]), 403, 'forward_forbidden', ['target' => 1]);
        // The host's veto, with its reason.
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $veto = static function (ChatMessageForwardingEvent $event): void {
            $event->deny('external_guest');
        };
        $dispatcher->addListener(ChatMessageForwardingEvent::class, $veto);
        self::assertError($this->forward($source, 'ana', 'r-2', ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 403, 'forward_forbidden', ['target' => 0, 'reason' => 'external_guest']);
        $dispatcher->removeListener(ChatMessageForwardingEvent::class, $veto);
        self::assertSame($before, $this->messageCount());

        // Not forwardable (the audited 404): a buzz line, a deleted message, a ticket's message without `from_support`.
        $buzz    = $chat->buzz($this->ana, $this->dm);
        $deleted = $chat->send($this->ana, $this->dm, 'gone');
        $chat->delete($this->ana, $deleted);
        $asked = $chat->send($this->luis, $ticket, 'help');
        foreach ([$buzz, $deleted] as $index => $message) {
            self::assertError($this->forward($message, 'ana', 'n-' . $index, ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]]), 404, 'not_found');
        }
        self::assertError($this->forward($asked, 'luis', 'n-t', ['targets' => [['conversationUuid' => $this->dm->getUuid()]]]), 404, 'not_found');
        // Into a ticket: support agents only (Luis asks in his own ticket, he is no agent).
        self::assertError($this->forward($source, 'luis', 'n-u', ['targets' => [['conversationUuid' => $ticket->getUuid()]]]), 403, 'forward_forbidden', ['target' => 0]);
    }

    public function testBodiesKeysScopesAndCaps(): void
    {
        $source = $this->get(ChatService::class)->send($this->luis, $this->dm, 'news');
        $url    = $this->messageUrl($source) . '/forward';
        $one    = ['targets' => [['conversationUuid' => $this->withBea->getUuid()]]];
        self::assertError($this->call('POST', $url, 'ana', 'personal', $this->json($one)), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', $url, 'ana', 'personal', $this->json($one), ['Idempotency-Key' => 'bad key!']), 400, 'idempotency_key_invalid');
        self::assertError($this->call('POST', $url, 'ana-read', 'personal', $this->json($one), ['Idempotency-Key' => 'k']), 403, 'insufficient_scope');
        $cases = [
            ['[1]', 400, 'invalid_json'],
            ['{', 400, 'invalid_json'],
            [$this->json(['targets' => [['conversationUuid' => $this->withBea->getUuid()]], 'text' => 'x']), 422, 'unsupported_field'],
            [$this->json([]), 422, 'invalid_targets'],
            [$this->json(['targets' => []]), 422, 'invalid_targets'],
            [$this->json(['targets' => 'x']), 422, 'invalid_targets'],
            [$this->json(['targets' => ['a' => ['conversationUuid' => $this->withBea->getUuid()]]]), 422, 'invalid_targets'],
            [$this->json(['targets' => [['conversationUuid' => $this->withBea->getUuid(), 'contactUuid' => 'x']]]), 422, 'invalid_targets'],
            [$this->json(['targets' => [['conversationUuid' => 1]]]), 422, 'invalid_targets'],
            [$this->json(['targets' => [['uuid' => 'x']]]), 422, 'invalid_targets'],
            [$this->json(['targets' => ['x']]), 422, 'invalid_targets'],
            // Over `max_targets` (3), duplicates included.
            [$this->json(['targets' => [['conversationUuid' => $this->withBea->getUuid()], ['conversationUuid' => $this->withBea->getUuid()], ['conversationUuid' => $this->withBea->getUuid()], ['conversationUuid' => $this->withBea->getUuid()]]]), 422, 'invalid_targets'],
            [$this->json($one + ['comment' => 7]), 422, 'invalid_comment'],
            [$this->json($one + ['comment' => str_repeat('a', 4001)]), 422, 'text_too_long'],
            [str_repeat(' ', 49_153), 400, 'invalid_json'],
        ];
        $before = $this->messageCount();
        foreach ($cases as $index => [$body, $status, $error]) {
            self::assertError($this->call('POST', $url, 'ana', 'personal', $body, ['Idempotency-Key' => 'b-' . $index]), $status, $error);
        }
        self::assertSame($before, $this->messageCount());
        // A blank comment is no comment.
        self::assertSame(Response::HTTP_CREATED, $this->forward($source, 'ana', 'b-ok', $one + ['comment' => '  '])->getStatusCode());
        self::assertSame($before + 1, $this->messageCount());
    }

    /**
     * A source deleted after the checks and before the unit's locks (here: by the host's veto listener, which runs between
     * them): under the lock the message is a tombstone, so nothing is written, the key's claim rolls back and the answer
     * is the 404 of a deleted message. The dock's route goes through the same forwarder.
     */
    public function testASourceDeletedMeanwhileWritesNothing(): void
    {
        $source     = $this->get(ChatService::class)->send($this->luis, $this->dm, 'deleted meanwhile');
        $connection = $this->em->getConnection();
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatMessageForwardingEvent::class, static function () use ($connection, $source): void {
            $connection->executeStatement('UPDATE nowo_chat_message SET deleted_at = ?, body = ? WHERE id = ?', ['2026-12-01 10:00:00', '', $source->getId()]);
        });
        $before = $this->messageCount();
        self::assertError($this->forward($source, 'ana', 'race-1', ['targets' => [['conversationUuid' => $this->withBea->getUuid()], ['contactUuid' => $this->bruno->getChatPublicId()]], 'comment' => 'look']), 404, 'not_found');
        self::assertSame($before, $this->messageCount());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_idempotency'), 'the claim was rolled back');
        // The direct conversation opened for Bruno went again (it holds nothing).
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'direct' AND id NOT IN (?, ?)", [$this->dm->getId(), $this->withBea->getId()]));
        self::assertSame([], $this->writes());
    }

    /**
     * The forwarder itself (dock and client API): a source the caller still holds as it read it, deleted in the database
     * meanwhile, is refused under the lock.
     */
    public function testTheForwarderReadsTheSourceAgainUnderTheLock(): void
    {
        $source = $this->get(ChatService::class)->send($this->luis, $this->dm, 'gone meanwhile');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET deleted_at = ?, body = ? WHERE id = ?', ['2026-12-01 10:00:00', '', $source->getId()]);
        self::assertTrue($source->isPinnable(), 'this request still holds the message as it read it');
        $before = $this->messageCount();
        try {
            $this->get(ChatForwarder::class)->forward($this->ana, $source, [['conversationUuid' => $this->withBea->getUuid()]], null, 'dock-race');
            self::fail('not refused');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('not_found', $refused->getMessage());
        }
        self::assertSame($before, $this->messageCount());
    }

    /**
     * Worker mode (kernel reset false): callers in two contexts on one kernel never see each other's targets.
     */
    public function testOneKernelServesManyCallers(): void
    {
        [$acme] = $this->acme();
        for ($round = 0; $round < 30; ++$round) {
            self::assertNotContains($acme->getUuid(), $this->targets('personal'));
            self::assertContains($acme->getUuid(), $this->targets('org:acme'));
            self::assertNotContains($this->withBea->getUuid(), array_column($this->ok('GET', self::API . '/forward-targets', 'luis')['targets'], 'conversationUuid'));
        }
    }

    /**
     * @return list<string|null> The conversation uuids of Ana's picker
     */
    private function targets(string $context): array
    {
        return array_column($this->ok('GET', self::API . '/forward-targets', 'ana', $context)['targets'], 'conversationUuid');
    }

    /**
     * @return array{ChatConversation, ChatMessage} The Acme channel (as Ana's) and a message of Luis in it
     */
    private function acme(): array
    {
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));

        return [$channel, $chat->send($this->luis, $channel, 'in acme')];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function forward(ChatMessage $source, string $token, string $key, array $body, string $context = 'personal'): Response
    {
        return $this->call('POST', $this->messageUrl($source) . '/forward', $token, $context, $this->json($body), ['Idempotency-Key' => $key]);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<ChatClientApiWriteEvent>
     */
    private function writes(): array
    {
        return array_values(array_filter($this->events, static fn (object $event): bool => $event instanceof ChatClientApiWriteEvent));
    }

    /**
     * @return list<ChatMessageForwardedEvent>
     */
    private function forwardedEvents(): array
    {
        return array_values(array_filter($this->events, static fn (object $event): bool => $event instanceof ChatMessageForwardedEvent));
    }

    private function messageCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');
    }

    private function messageUrl(ChatMessage $message): string
    {
        return self::API . '/conversations/' . $message->getConversation()->getUuid() . '/messages/' . $message->getUuid();
    }
}
