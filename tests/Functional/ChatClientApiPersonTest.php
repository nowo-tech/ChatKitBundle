<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Realtime\ChatTopics;
use Nowo\ChatKitBundle\Repository\ChatQuickReplyRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function in_array;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.34 (spec 019): the person through the client API — status, automatic reply, settings, quick replies, close all read,
 * typing and buzz — with the dock's rules for the token's person only; every refusal path (scopes, keys, bodies, the
 * dock's values, another person's ids, out-of-context conversations), replays, the typing budget and the realtime
 * signals.
 */
final class ChatClientApiPersonTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    private ChatConversation $dm;

    /** @var list<ChatClientApiWriteEvent> */
    private array $events = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'limits'     => ['typing_per_minute' => 3],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->bea  = $this->user('Bea');
        $chat       = $this->get(ChatService::class);
        $this->dm   = $chat->openDirect($this->ana, $this->luis);
        $chat->send($this->luis, $this->dm, 'hello');
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('luis', $this->luis, self::RW, null, 'tok-luis');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->luis->getChatPublicId() => true];
        $dispatcher                    = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testMeAdvertisesThePersonToATokenThatMayWrite(): void
    {
        $features = $this->ok('GET', self::API . '/me', 'ana')['features'];
        foreach (['person', 'status', 'autoReply', 'settings', 'quickReplies', 'quickReplyWrite', 'closeRead', 'typing', 'buzz'] as $flag) {
            self::assertTrue($features[$flag], $flag);
        }
        self::assertFalse($features['sidebarState'], 'the sidebar state is stored on the device by default');
        $features = $this->ok('GET', self::API . '/me', 'ana-read')['features'];
        self::assertTrue($features['person']);
        self::assertTrue($features['quickReplies']);
        foreach (['status', 'autoReply', 'settings', 'quickReplyWrite', 'closeRead', 'typing', 'buzz', 'sidebarState'] as $flag) {
            self::assertFalse($features[$flag], $flag);
        }
        self::assertSame(3, $this->ok('GET', self::API . '/me', 'ana')['limits']['typingPerMinute']);
    }

    public function testThePersonReadsOnlyTheirOwnState(): void
    {
        $settings = $this->get(ChatUserSettingsRepository::class);
        $luis     = $settings->forUser($this->luis);
        $luis->setStatus('dnd', 'Luis only');
        $settings->save($luis);

        $person = $this->ok('GET', self::API . '/person', 'ana-read');
        self::assertSame(['status' => 'available', 'text' => null, 'emoji' => null, 'expiresAt' => null], $person['status']);
        self::assertSame(['enabled' => false, 'text' => '', 'when' => 'status', 'from' => null, 'until' => null, 'mentions' => false], $person['autoReply']);
        self::assertSame('pop', $person['settings']['sound']);
        self::assertNull($person['sidebar']);
        self::assertSame(['available', 'busy', 'away', 'dnd', 'invisible'], $person['options']['statuses']);
        self::assertContains('presenceVisible', $person['options']['settingKeys']);
        self::assertSame(['recent', 'unread'], $person['options']['sidebarModes']);
        // The sidebar route is not offered with device storage.
        self::assertError($this->write('PATCH', '/person/sidebar', 'ana', 'k', ['mode' => 'unread']), 404, 'not_found');
    }

    public function testTheStatusIsTheDocksAndReachesTheDirectContacts(): void
    {
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $answer              = $this->write('PUT', '/person/status', 'ana', 's1', ['status' => 'busy', 'text' => ' In a meeting ', 'emoji' => '📅', 'clearAfter' => '1h']);
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $body = self::decode($answer);
        self::assertSame(['busy', 'In a meeting', '📅'], [$body['status']['status'], $body['status']['text'], $body['status']['emoji']]);
        self::assertNotNull($body['status']['expiresAt']);
        self::assertFalse($body['replayed']);
        self::assertSame('busy', $this->get(ChatUserSettingsRepository::class)->forUser($this->ana)->getStatus(new DateTimeImmutable()));
        // The dock's signals: Luis (a direct contact) gets `status`, Ana's own devices `my_status`.
        self::assertSame(['status', 'my_status'], $realtime->types());
        self::assertSame([ChatTopics::forUser($this->luis->getChatPublicId())], self::event($realtime, 0)['topics']);
        self::assertSame([ChatTopics::forUser($this->ana->getChatPublicId())], self::event($realtime, 1)['topics']);

        // A replay answers the state now and signals nothing.
        $realtime->published = [];
        $replay              = self::decode($this->write('PUT', '/person/status', 'ana', 's1', ['status' => 'busy', 'text' => ' In a meeting ', 'emoji' => '📅', 'clearAfter' => '1h']));
        self::assertTrue($replay['replayed']);
        self::assertSame([], $realtime->published);
        self::assertError($this->write('PUT', '/person/status', 'ana', 's1', ['status' => 'away']), 422, 'idempotency_mismatch');
        self::assertSame([[ChatClientApiWriteEvent::STATUS, '', null, false], [ChatClientApiWriteEvent::STATUS, '', null, true]], array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->conversationUuid, $event->messageUuid, $event->replayed], $this->events));

        // The dock's values and lengths; nothing is stored on a refusal.
        foreach ([
            ['status' => 'sleeping'],
            ['status' => 'busy', 'emoji' => 'ab'],
            ['status' => 'busy', 'emoji' => str_repeat('😀', 17)],
            ['status' => 'busy', 'text' => str_repeat('x', 81)],
            ['status' => 'busy', 'clearAfter' => 'year'],
            ['status' => 'busy', 'text' => 12],
            [],
        ] as $i => $invalid) {
            self::assertError($this->write('PUT', '/person/status', 'ana', 'bad-' . $i, $invalid), 422, 'invalid_status');
        }
        self::assertError($this->write('PUT', '/person/status', 'ana', 'f', ['status' => 'busy', 'colour' => 'red']), 422, 'unsupported_field');
        self::assertError($this->call('PUT', self::API . '/person/status', 'ana', 'personal', '[1]', ['Idempotency-Key' => 'j']), 400, 'invalid_json');
        self::assertError($this->call('PUT', self::API . '/person/status', 'ana', 'personal', '{"status":"away"}'), 400, 'idempotency_key_required');
        self::assertError($this->call('PUT', self::API . '/person/status', 'ana', 'personal', '{"status":"away"}', ['Idempotency-Key' => 'bad key']), 400, 'idempotency_key_invalid');
        // A chat:read-only token writes nothing of the person: 403 insufficient_scope (not the 404 of writes off).
        self::assertError($this->write('PUT', '/person/status', 'ana-read', 'r', ['status' => 'away']), 403, 'insufficient_scope');
        self::assertError($this->write('PATCH', '/person/settings', 'ana-read', 'r2', ['volume' => 5]), 403, 'insufficient_scope');
        self::assertError($this->write('POST', '/person/quick-replies', 'ana-read', 'r3', ['title' => 't', 'body' => 'b']), 403, 'insufficient_scope');
        self::assertSame('busy', $this->ok('GET', self::API . '/person', 'ana')['status']['status']);
        // Luis's own state is never touched.
        self::assertSame('available', $this->ok('GET', self::API . '/person', 'luis')['status']['status']);
    }

    public function testInvisibleIsOfflineToTheContactsWithoutText(): void
    {
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        self::assertSame(200, $this->write('PUT', '/person/status', 'ana', 'i', ['status' => 'invisible', 'text' => 'secret'])->getStatusCode());
        $toLuis = self::event($realtime, 0)['payload'];
        self::assertSame('offline', $toLuis['status']);
        self::assertArrayNotHasKey('text', $toLuis, 'ids-only events never carry the text');
    }

    public function testTheAutomaticReplyFollowsTheDocksRules(): void
    {
        $body = self::decode($this->write('PUT', '/person/auto-reply', 'ana', 'a1', ['enabled' => true, 'text' => 'On holiday', 'when' => 'range', 'from' => '2026-12-24T00:00:00+00:00', 'until' => '2027-01-07T00:00:00+00:00', 'mentions' => true]));
        self::assertSame(['enabled' => true, 'text' => 'On holiday', 'when' => 'range', 'from' => '2026-12-24T00:00:00+00:00', 'until' => '2027-01-07T00:00:00+00:00', 'mentions' => true], $body['autoReply']);
        foreach ([
            ['enabled' => true, 'text' => ' ', 'when' => 'status'],
            ['enabled' => true, 'text' => 'x', 'when' => 'range', 'from' => '2027-01-07', 'until' => '2026-12-24'],
            ['enabled' => true, 'text' => 'x', 'when' => 'range', 'from' => 'not a date', 'until' => '2026-12-24'],
            ['enabled' => 'yes', 'text' => 'x'],
            ['enabled' => false, 'text' => str_repeat('x', 501)],
            ['enabled' => false, 'when' => 'sometimes'],
            ['enabled' => false, 'mentions' => 1],
            ['enabled' => false, 'from' => 5],
        ] as $i => $invalid) {
            self::assertError($this->write('PUT', '/person/auto-reply', 'ana', 'bad-' . $i, $invalid), 422, 'invalid_auto_reply');
        }
        self::assertTrue($this->ok('GET', self::API . '/person', 'ana')['autoReply']['enabled'], 'a refusal stores nothing');
        self::assertSame(ChatClientApiWriteEvent::AUTO_REPLY, $this->events[0]->action);
    }

    public function testSettingsAreAllOrNothing(): void
    {
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $body                = self::decode($this->write('PATCH', '/person/settings', 'ana', 'p1', ['volume' => 40, 'soundMessage' => 'bell', 'sendKey' => 'ctrl_enter', 'presenceVisible' => false]));
        self::assertSame([40, 'bell', 'ctrl_enter', false], [$body['settings']['volume'], $body['settings']['sound'], $body['settings']['sendKey'], $body['settings']['presence']]);
        self::assertSame(['prefs'], $realtime->types());
        self::assertSame([ChatTopics::forUser($this->ana->getChatPublicId())], self::event($realtime, 0)['topics'], 'only the person\'s own devices');

        foreach ([
            [],
            ['volume' => 50, 'soundMessage' => 'trumpet'],
            ['volume' => 101],
            ['volume' => '50'],
            ['push' => true],
            ['unknown' => true],
            ['sendKey' => 'shift_enter'],
            ['emailDigest' => 'no'],
        ] as $i => $invalid) {
            self::assertError($this->write('PATCH', '/person/settings', 'ana', 'bad-' . $i, $invalid), 422, 'invalid_setting');
        }
        $settings = $this->ok('GET', self::API . '/person', 'ana')['settings'];
        self::assertSame(40, $settings['volume'], 'the valid key of a refused body is not stored either');
        self::assertSame(80, $this->ok('GET', self::API . '/person', 'luis')['settings']['volume']);
    }

    public function testShareReadTimesOffBehavesAsTheDock(): void
    {
        self::assertFalse(self::decode($this->write('PATCH', '/person/settings', 'ana', 'rt', ['shareReadTimes' => false]))['settings']['shareReadTimes']);
        self::assertFalse($this->get(ChatUserSettingsRepository::class)->forUser($this->ana)->isShareReadTimes());
    }

    public function testQuickRepliesAreTheCallersOwn(): void
    {
        self::assertSame(['quickReplies' => []], $this->ok('GET', self::API . '/person/quick-replies', 'ana-read'));
        $added = $this->write('POST', '/person/quick-replies', 'ana', 'q1', ['title' => ' Thanks ', 'body' => 'Thank you!']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getContent());
        $reply = self::decode($added)['quickReply'];
        self::assertSame(['Thanks', 'Thank you!'], [$reply['title'], $reply['body']]);

        // A double tap (the same key) adds one.
        $again = $this->write('POST', '/person/quick-replies', 'ana', 'q1', ['title' => ' Thanks ', 'body' => 'Thank you!']);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame(['quickReply' => $reply, 'replayed' => true], self::decode($again));
        self::assertCount(1, $this->ok('GET', self::API . '/person/quick-replies', 'ana')['quickReplies']);

        $edited = self::decode($this->write('PATCH', '/person/quick-replies/' . $reply['id'], 'ana', 'e1', ['title' => 'Thx', 'body' => 'Thanks a lot']));
        self::assertSame(['id' => $reply['id'], 'title' => 'Thx', 'body' => 'Thanks a lot'], $edited['quickReply']);

        // Luis's quick reply is an unknown id to Ana, whatever the route.
        $luis = new ChatQuickReply($this->luis, 'Mine', 'Luis only');
        $this->get(ChatQuickReplyRepository::class)->save($luis);
        $denied = count($this->denied);
        self::assertError($this->write('PATCH', '/person/quick-replies/' . $luis->getId(), 'ana', 'e2', ['title' => 'x', 'body' => 'y']), 404, 'not_found');
        self::assertError($this->call('DELETE', self::API . '/person/quick-replies/' . $luis->getId(), 'ana', 'personal', null, ['Idempotency-Key' => 'd0']), 404, 'not_found');
        self::assertError($this->call('DELETE', self::API . '/person/quick-replies/999999', 'ana', 'personal', null, ['Idempotency-Key' => 'd9']), 404, 'not_found');
        self::assertCount($denied + 3, $this->denied, 'audited 404s');
        self::assertSame(['Luis only'], array_column($this->ok('GET', self::API . '/person/quick-replies', 'luis')['quickReplies'], 'body'));

        foreach ([['title' => '', 'body' => 'x'], ['title' => 'x', 'body' => str_repeat('y', 2001)], ['title' => str_repeat('t', 81), 'body' => 'x'], ['title' => 1, 'body' => 'x'], ['body' => 'x']] as $i => $invalid) {
            self::assertError($this->write('POST', '/person/quick-replies', 'ana', 'bad-' . $i, $invalid), 422, 'invalid_quick_reply');
            self::assertError($this->write('PATCH', '/person/quick-replies/' . $reply['id'], 'ana', 'bade-' . $i, $invalid), 422, 'invalid_quick_reply');
        }
        self::assertError($this->write('POST', '/person/quick-replies', 'ana', 'f', ['title' => 'x', 'body' => 'y', 'shared' => true]), 422, 'unsupported_field');

        $removed = $this->call('DELETE', self::API . '/person/quick-replies/' . $reply['id'], 'ana', 'personal', null, ['Idempotency-Key' => 'd1']);
        self::assertSame(['deleted' => true, 'replayed' => false], self::decode($removed));
        self::assertSame(['deleted' => true, 'replayed' => true], self::decode($this->call('DELETE', self::API . '/person/quick-replies/' . $reply['id'], 'ana', 'personal', null, ['Idempotency-Key' => 'd1'])));
        self::assertError($this->call('DELETE', self::API . '/person/quick-replies/' . $reply['id'], 'ana', 'personal', null, ['Idempotency-Key' => 'd2']), 404, 'not_found');
        self::assertError($this->write('PATCH', '/person/quick-replies/' . $reply['id'], 'ana', 'e3', ['title' => 'x', 'body' => 'y']), 404, 'not_found');
        // A replay of the add whose quick reply was removed since.
        self::assertSame(['quickReply' => null, 'replayed' => true], self::decode($this->write('POST', '/person/quick-replies', 'ana', 'q1', ['title' => ' Thanks ', 'body' => 'Thank you!'])));
        self::assertSame(
            [ChatClientApiWriteEvent::QUICK_REPLY_ADD, ChatClientApiWriteEvent::QUICK_REPLY_ADD, ChatClientApiWriteEvent::QUICK_REPLY_EDIT, ChatClientApiWriteEvent::QUICK_REPLY_REMOVE, ChatClientApiWriteEvent::QUICK_REPLY_REMOVE, ChatClientApiWriteEvent::QUICK_REPLY_ADD],
            array_map(static fn (ChatClientApiWriteEvent $event): string => $event->action, $this->events),
        );
    }

    public function testTheQuickReplyCapHolds(): void
    {
        $replies = $this->get(ChatQuickReplyRepository::class);
        for ($i = 0; $i < ChatQuickReply::MAX_PER_USER; ++$i) {
            $replies->save(new ChatQuickReply($this->ana, 'r' . $i, 'body ' . $i));
        }
        self::assertError($this->write('POST', '/person/quick-replies', 'ana', 'over', ['title' => 'one more', 'body' => 'x']), 422, 'too_many_quick_replies');
        self::assertSame(ChatQuickReply::MAX_PER_USER, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_quick_reply'));
        // Luis is not affected by Ana's count.
        self::assertSame(201, $this->write('POST', '/person/quick-replies', 'luis', 'mine', ['title' => 'one', 'body' => 'x'])->getStatusCode());
    }

    public function testCloseAllReadFollowsTheRequestsContext(): void
    {
        $chat    = $this->get(ChatService::class);
        $withBea = $chat->openDirect($this->ana, $this->bea);
        $chat->send($this->bea, $withBea, 'unread for Ana');
        $chat->markRead($this->ana, $this->dm, (int) $this->lastId($this->dm));
        $acme = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->send($this->ana, $acme, 'in acme');

        // Personal context: the read direct conversation only; the channel is outside it, Bea's has an unread message.
        $body = self::decode($this->call('POST', self::API . '/conversations/close-read', 'ana', 'personal', null, ['Idempotency-Key' => 'c1']));
        self::assertSame(['closed' => 1, 'replayed' => false], $body);
        self::assertSame([$this->dm->getUuid()], $this->closedUuids());
        self::assertSame(['closed' => 1, 'replayed' => true], self::decode($this->call('POST', self::API . '/conversations/close-read', 'ana', 'personal', null, ['Idempotency-Key' => 'c1'])));

        // Acme context: the channel (Ana's own message, nothing unread).
        self::assertSame(['closed' => 1, 'replayed' => false], self::decode($this->call('POST', self::API . '/conversations/close-read', 'ana', 'org:acme', null, ['Idempotency-Key' => 'c1'])), 'the key is scoped to the context');
        self::assertSame([$this->dm->getUuid(), $acme->getUuid()], $this->closedUuids());
        // Only Ana's list: Luis keeps the conversation.
        self::assertContains($this->dm->getUuid(), array_column($this->ok('GET', self::API . '/conversations', 'luis')['conversations'], 'uuid'));
        self::assertError($this->call('POST', self::API . '/conversations/close-read', 'ana-read', 'personal', null, ['Idempotency-Key' => 'c2']), 403, 'insufficient_scope');
        self::assertSame(ChatClientApiWriteEvent::CLOSE_READ, $this->events[0]->action);
    }

    public function testTypingReachesTheConversationsReadersInTheContextOnly(): void
    {
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $chat                = $this->get(ChatService::class);
        $acme                = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $typing              = self::API . '/conversations/' . $this->dm->getUuid() . '/typing';

        self::assertSame(['ok' => true, 'sent' => true], $this->ok('POST', $typing, 'ana'));
        self::assertSame(['typing'], $realtime->types());
        self::assertSame([ChatTopics::forUser($this->luis->getChatPublicId())], self::event($realtime, 0)['topics'], 'Luis only, never the typist');
        self::assertSame([], $this->events, 'nothing is written');

        // The Acme channel is outside the personal context: the audited 404, and no signal.
        $realtime->published = [];
        $denied              = count($this->denied);
        self::assertError($this->call('POST', self::API . '/conversations/' . $acme->getUuid() . '/typing', 'ana'), 404, 'not_found');
        self::assertCount($denied + 1, $this->denied);
        self::assertSame([], $realtime->published);
        // A channel the person may read but not write: the ping is dropped, with no audited denial.
        $reader                                                    = $this->user('Reader Rui');
        $this->contexts()->acmeMembers[$reader->getChatPublicId()] = true;
        $this->tokens()->grant('reader', $reader, self::RW, null, 'tok-reader');
        self::assertSame(['ok' => true, 'sent' => false], $this->ok('POST', self::API . '/conversations/' . $acme->getUuid() . '/typing', 'reader', 'org:acme'));
        self::assertCount($denied + 1, $this->denied, 'no denial for a read-only conversation');
        self::assertSame([], $realtime->published);
        // No key needed; a token without chat:write may not type.
        self::assertError($this->call('POST', $typing, 'ana-read'), 403, 'insufficient_scope');

        // The budget (3 a minute here, the dock's key): over it the ping is dropped, never a 429.
        self::assertSame(['ok' => true, 'sent' => true], $this->ok('POST', self::API . '/conversations/' . $acme->getUuid() . '/typing', 'ana', 'org:acme'));
        self::assertSame(['ok' => true, 'sent' => false], $this->ok('POST', $typing, 'ana'));
        self::assertSame(['ok' => true, 'sent' => false], $this->ok('POST', self::API . '/conversations/00000000-0000-4000-8000-000000000000/typing', 'ana'), 'over the budget nothing is read');
        // The dock's budget is the same one.
        $limiter = $this->kernel->getContainer()->get('limiter.nowo_chat_typing');
        assert($limiter instanceof RateLimiterFactoryInterface);
        self::assertFalse($limiter->create('nowo_chat_typing_' . $this->ana->getChatPublicId())->consume()->isAccepted());
        // Luis's budget is his own.
        self::assertSame(['ok' => true, 'sent' => true], $this->ok('POST', $typing, 'luis'));
    }

    public function testBuzzIsTheDocks(): void
    {
        $chat = $this->get(ChatService::class);
        $acme = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $buzz = self::API . '/conversations/' . $this->dm->getUuid() . '/buzz';

        $first = $this->call('POST', $buzz, 'ana', 'personal', null, ['Idempotency-Key' => 'b1']);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getContent());
        $message = self::decode($first)['message'];
        self::assertSame('buzz', $message['kind']);
        // A replay spends no buzz budget and answers the same line.
        $replay = $this->call('POST', $buzz, 'ana', 'personal', null, ['Idempotency-Key' => 'b1']);
        self::assertSame(200, $replay->getStatusCode());
        self::assertSame($message['uuid'], self::decode($replay)['message']['uuid']);
        // Another buzz within the interval (the dock's budget).
        $soon = $this->call('POST', $buzz, 'ana', 'personal', null, ['Idempotency-Key' => 'b2']);
        self::assertError($soon, 429, 'buzz_too_soon');
        self::assertNotNull($soon->headers->get('Retry-After'));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE kind = 'buzz'"));

        self::assertError($this->call('POST', self::API . '/conversations/' . $acme->getUuid() . '/buzz', 'ana', 'org:acme', null, ['Idempotency-Key' => 'b3']), 422, 'buzz_direct_only');
        self::assertError($this->call('POST', self::API . '/conversations/' . $acme->getUuid() . '/buzz', 'ana', 'personal', null, ['Idempotency-Key' => 'b4']), 404, 'not_found');
        self::assertError($this->call('POST', $buzz, 'ana', 'personal'), 400, 'idempotency_key_required');
        $events = array_values(array_filter($this->events, static fn (ChatClientApiWriteEvent $event): bool => $event->action === ChatClientApiWriteEvent::BUZZ));
        self::assertSame([[$this->dm->getUuid(), $message['uuid'], false], [$this->dm->getUuid(), $message['uuid'], true]], array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->conversationUuid, $event->messageUuid, $event->replayed], $events));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(string $method, string $path, string $token, string $key, array $body): Response
    {
        return $this->call($method, self::API . $path, $token, 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    /**
     * @return array{topics: list<string>, payload: array<string, mixed>}
     */
    private static function event(RecordingRealtime $realtime, int $index): array
    {
        $published = $realtime->published;
        self::assertArrayHasKey($index, $published, 'event ' . $index . ' published');

        return $published[$index];
    }

    private function lastId(ChatConversation $conversation): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT MAX(id) FROM nowo_chat_message WHERE conversation_id = ?', [$conversation->getId()]);
    }

    /**
     * @return list<string> Uuids of the conversations Ana closed, by id
     */
    private function closedUuids(): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn('SELECT c.uuid FROM nowo_chat_participant p JOIN nowo_chat_conversation c ON c.id = p.conversation_id WHERE p.user_id = ? AND p.archived_at IS NOT NULL ORDER BY c.id', [$this->ana->getId()]);

        return array_values(array_map(strval(...), array_filter($rows, static fn (mixed $uuid): bool => !in_array($uuid, [null, ''], true))));
    }
}
