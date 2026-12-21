<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Controller\ChatApiController;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_column;
use function array_keys;
use function array_map;
use function assert;
use function base64_encode;
use function is_string;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * 2.13 (Beacon Desktop, CLIENTS request 2026-11-29): mute and unmute, the member search, the #reference search and the
 * mentions feed of the client API, with the web UI's rules (ChatVoter::VIEW for the token's person, then the context
 * policy), the scopes (`chat:read`, `chat:write` for the mute), the `{ok, error, request_id}` envelope and one uniform
 * 404 for anything the caller may not see.
 */
final class ChatClientApiConversationToolsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    /** @var list<ChatClientApiWriteEvent> */
    private array $writes = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'limits'     => ['references_per_minute' => 5],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->bea  = $this->user('Bea');
        $this->tokens()->grant('ana-rw', $this->ana, self::RW, null, 'tok-ana-rw');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('luis-read', $this->luis, [ChatClientPrincipal::SCOPE_READ], null, 'tok-luis-read');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->bea->getChatPublicId() => true];
        $dispatcher                    = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->writes[] = $event;
        });
    }

    public function testMeOffersTheNewRoutes(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana-rw');
        self::assertTrue($me['features']['mute']);
        self::assertTrue($me['features']['members']);
        self::assertTrue($me['features']['references']);
        self::assertTrue($me['features']['mentions']);
        self::assertSame(ChatApiController::MAX_MUTE_MINUTES, $me['limits']['muteMaxMinutes']);
        self::assertSame(20, $me['limits']['membersMax']);
        self::assertSame(100, $me['limits']['mentionsPageMax']);
    }

    public function testMuteAndUnmuteAsTheWebUi(): void
    {
        $direct = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $url    = self::API . '/conversations/' . $direct->getUuid() . '/mute';

        // Timed mute: only Ana's row changes; the list shows it.
        $timed = $this->ok('POST', $url, 'ana-rw', 'personal', '{"minutes":60}');
        self::assertTrue($timed['ok']);
        self::assertIsString($timed['mutedUntil']);
        $until = new DateTimeImmutable($timed['mutedUntil']);
        self::assertGreaterThan(new DateTimeImmutable('+59 minutes'), $until);
        self::assertLessThan(new DateTimeImmutable('+61 minutes'), $until);
        self::assertSame($timed['mutedUntil'], $this->ok('GET', self::API . '/conversations/' . $direct->getUuid(), 'ana-rw')['conversation']['mutedUntil']);
        self::assertNull($this->get(ChatParticipantRepository::class)->findOneFor($direct, $this->luis)?->getMutedUntil());

        // Without minutes (an empty body or an empty object): until unmuted.
        self::assertSame('9999-12-31T23:59:59+00:00', $this->ok('POST', $url, 'ana-rw')['mutedUntil']);
        self::assertSame('9999-12-31T23:59:59+00:00', $this->ok('POST', $url, 'ana-rw', 'personal', '{}')['mutedUntil']);

        // Unmute (twice: idempotent).
        self::assertSame(['ok' => true, 'mutedUntil' => null], $this->ok('DELETE', $url, 'ana-rw'));
        self::assertSame(['ok' => true, 'mutedUntil' => null], $this->ok('DELETE', $url, 'ana-rw'));
        self::assertNull($this->ok('GET', self::API . '/conversations/' . $direct->getUuid(), 'ana-rw')['conversation']['mutedUntil']);
        self::assertSame(
            [ChatClientApiWriteEvent::MUTE, ChatClientApiWriteEvent::MUTE, ChatClientApiWriteEvent::MUTE, ChatClientApiWriteEvent::UNMUTE, ChatClientApiWriteEvent::UNMUTE],
            array_map(static fn (ChatClientApiWriteEvent $event): string => $event->action, $this->writes),
        );
        self::assertSame([$direct->getUuid(), null, 'tok-ana-rw', 'personal'], [$this->writes[0]->conversationUuid, $this->writes[0]->messageUuid, $this->writes[0]->tokenId, $this->writes[0]->contextKey]);

        // Unmuting a conversation one never joined writes nothing.
        $channel = $this->channel($this->bea);
        self::assertSame(['ok' => true, 'mutedUntil' => null], $this->ok('DELETE', self::API . '/conversations/' . $channel->getUuid() . '/mute', 'ana-rw', 'org:acme'));
        self::assertNull($this->get(ChatParticipantRepository::class)->findOneFor($channel, $this->ana));
    }

    public function testMuteRefusals(): void
    {
        $direct  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $channel = $this->channel($this->ana);
        $url     = self::API . '/conversations/' . $direct->getUuid() . '/mute';

        self::assertError($this->call('POST', $url, 'ana-read'), 403, 'insufficient_scope');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '{"minutes":0}'), 422, 'invalid_mute');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '{"minutes":525601}'), 422, 'invalid_mute');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '{"minutes":"60"}'), 422, 'invalid_mute');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '{"minutes":60,"until":"2030-01-01"}'), 422, 'unsupported_field');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '[1]'), 400, 'invalid_json');
        self::assertError($this->call('POST', $url, 'ana-rw', 'personal', '{'), 400, 'invalid_json');
        // Out of the request's context, foreign or unknown: the uniform 404.
        self::assertError($this->call('POST', self::API . '/conversations/' . $channel->getUuid() . '/mute', 'ana-rw', 'personal'), 404, 'not_found');
        $this->tokens()->grant('bea-rw', $this->bea, self::RW, null, 'tok-bea-rw');
        self::assertError($this->call('POST', $url, 'bea-rw'), 404, 'not_found');
        self::assertError($this->call('DELETE', self::API . '/conversations/00000000-0000-4000-8000-000000000000/mute', 'ana-rw'), 404, 'not_found');
        self::assertSame([], $this->writes, 'nothing written');
        self::assertNull($this->get(ChatParticipantRepository::class)->findOneFor($direct, $this->ana)?->getMutedUntil());
    }

    public function testCloseAndReopenForTheCallerOnlyAsTheWebUisArchive(): void
    {
        // 2.18 (Beacon Desktop): the web UI's per-viewer archive, through the same service.
        self::assertTrue($this->ok('GET', self::API . '/me', 'ana-rw')['features']['close']);
        $direct = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        // 2.28: an empty direct conversation is in no list.
        $this->get(ChatService::class)->send($this->ana, $direct, 'Hi');
        $url   = self::API . '/conversations/' . $direct->getUuid() . '/close';
        $uuids = fn (string $query): array => array_column($this->ok('GET', self::API . '/conversations' . $query, 'ana-rw')['conversations'], 'uuid');

        self::assertSame(['ok' => true, 'closed' => true], $this->ok('POST', $url, 'ana-rw'));
        self::assertSame(['ok' => true, 'closed' => true], $this->ok('POST', $url, 'ana-rw'));
        self::assertSame([], $uuids(''));
        self::assertSame([$direct->getUuid()], $uuids('?closed=1'));
        self::assertSame([$direct->getUuid()], $uuids('?archived=1'));
        self::assertTrue($this->ok('GET', self::API . '/conversations/' . $direct->getUuid(), 'ana-rw')['conversation']['archived']);
        // Only Ana's list: Luis still has it open.
        self::assertNotNull($this->get(ChatParticipantRepository::class)->findOneFor($direct, $this->ana)?->getArchivedAt());
        self::assertNull($this->get(ChatParticipantRepository::class)->findOneFor($direct, $this->luis)?->getArchivedAt());

        self::assertSame(['ok' => true, 'closed' => false], $this->ok('DELETE', $url, 'ana-rw'));
        self::assertSame([$direct->getUuid()], $uuids(''));
        self::assertSame([], $uuids('?closed=1'));
        self::assertSame(
            [ChatClientApiWriteEvent::CLOSE, ChatClientApiWriteEvent::CLOSE, ChatClientApiWriteEvent::REOPEN],
            array_map(static fn (ChatClientApiWriteEvent $event): string => $event->action, $this->writes),
        );
        self::assertSame([$direct->getUuid(), null, 'tok-ana-rw', 'personal'], [$this->writes[0]->conversationUuid, $this->writes[0]->messageUuid, $this->writes[0]->tokenId, $this->writes[0]->contextKey]);
    }

    public function testCloseRefusalsMatchTheOtherRoutes(): void
    {
        $direct  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $channel = $this->channel($this->ana);
        $url     = self::API . '/conversations/' . $direct->getUuid() . '/close';

        self::assertError($this->call('POST', $url, 'ana-read'), 403, 'insufficient_scope');
        // Out of the request's context, foreign or unknown: the uniform 404 (a private conversation is never revealed).
        self::assertError($this->call('POST', self::API . '/conversations/' . $channel->getUuid() . '/close', 'ana-rw', 'personal'), 404, 'not_found');
        $this->tokens()->grant('bea-rw', $this->bea, self::RW, null, 'tok-bea-rw');
        self::assertError($this->call('POST', $url, 'bea-rw'), 404, 'not_found');
        self::assertError($this->call('DELETE', self::API . '/conversations/00000000-0000-4000-8000-000000000000/close', 'ana-rw'), 404, 'not_found');
        self::assertSame([], $this->writes, 'nothing written');
        self::assertNull($this->get(ChatParticipantRepository::class)->findOneFor($direct, $this->ana)?->getArchivedAt());
    }

    public function testTheMemberSearchIsTheWebUis(): void
    {
        $channel = $this->channel($this->ana);
        $this->channel($this->luis);
        $this->channel($this->bea);
        $url = self::API . '/conversations/' . $channel->getUuid() . '/members';

        $all = $this->ok('GET', $url, 'ana-read', 'org:acme');
        self::assertTrue($all['ok']);
        self::assertSame(['Bea', 'Luis'], array_column($all['members'], 'name'), 'sorted, without the caller');
        self::assertSame($this->bea->getChatPublicId(), $all['members'][0]['uuid']);
        self::assertSame(['uuid', 'name', 'initials', 'avatarUrl', 'status', 'statusText', 'statusEmoji'], array_keys($all['members'][0]));
        self::assertSame(['Luis'], array_column($this->ok('GET', $url . '?q=LU', 'ana-read', 'org:acme')['members'], 'name'));
        self::assertSame([], $this->ok('GET', $url . '?q=nobody', 'ana-read', 'org:acme')['members']);

        // A former member is not listed; the channel is outside `personal`; a stranger gets the uniform 404.
        $this->rename($this->bea, 'Stranger Bea', $channel);
        self::assertSame(['Luis'], array_column($this->ok('GET', $url, 'ana-read', 'org:acme')['members'], 'name'));
        self::assertError($this->call('GET', $url, 'ana-read', 'personal'), 404, 'not_found');
        $direct = $this->get(ChatService::class)->openDirect($this->ana, $this->bea);
        self::assertError($this->call('GET', self::API . '/conversations/' . $direct->getUuid() . '/members', 'luis-read'), 404, 'not_found');
    }

    public function testTheReferenceSearchIsTheWebUis(): void
    {
        $channel = $this->channel($this->ana);
        $direct  = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $url     = self::API . '/conversations/' . $channel->getUuid() . '/references';

        $types = $this->ok('GET', $url, 'ana-read', 'org:acme');
        self::assertSame(['ok' => true, 'types' => [['key' => 'task', 'label' => 'Task', 'icon' => 'task']], 'references' => []], $types);
        $found = $this->ok('GET', $url . '?type=task&q=', 'ana-read', 'org:acme')['references'];
        self::assertSame(['1', '2', '4'], array_column($found, 'id'), 'Acme items only; another provider\'s type never');
        self::assertSame(['type' => 'task', 'id' => '1', 'title' => 'Deploy the API', 'url' => '/tasks/1', 'subtitle' => 'Acme · Doing', 'badge' => 'High', 'tone' => 'success'], $found[0]);
        self::assertNull($found[2]['url'], 'not a safe link');
        self::assertSame('neutral', $found[2]['tone']);
        // A direct conversation: items both people may open (Luis may not open Ana's secret plan).
        self::assertSame(['1', '3', '4'], array_column($this->ok('GET', self::API . '/conversations/' . $direct->getUuid() . '/references?type=*', 'ana-read')['references'], 'id'));
        // The budget is the person's, shared with the web UI (5 per minute here): 429 + Retry-After.
        $this->ok('GET', $url . '?type=task&q=deploy', 'ana-read', 'org:acme');
        $this->ok('GET', $url . '?type=task&q=deploy', 'ana-read', 'org:acme');
        $limited = $this->call('GET', $url . '?type=task&q=deploy', 'ana-read', 'org:acme');
        self::assertError($limited, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        // Out of context and strangers: the uniform 404 (no budget spent).
        self::assertError($this->call('GET', $url, 'luis-read', 'org:acme'), 403, 'context_forbidden');
        self::assertError($this->call('GET', $url, 'ana-read', 'personal'), 404, 'not_found');
    }

    public function testWithoutReferenceProvidersTheSearchAnswers404(): void
    {
        // Audit ZEY-I1: no provider means no search: `me.features.references` is false and the route answers 404 before
        // it spends any reference budget (5 per minute here).
        $channel = $this->channel($this->ana);
        (new ReflectionProperty(ChatReferences::class, 'byKey'))->setValue($this->get(ChatReferences::class), []);
        self::assertFalse($this->ok('GET', self::API . '/me', 'ana-read')['features']['references']);
        for ($i = 0; $i < 6; ++$i) {
            self::assertError($this->call('GET', self::API . '/conversations/' . $channel->getUuid() . '/references?type=task&q=', 'ana-read', 'org:acme'), 404, 'not_found');
        }
    }

    public function testTheMentionsFeedFollowsTheConversationRules(): void
    {
        $chat    = $this->get(ChatService::class);
        $direct  = $chat->openDirect($this->ana, $this->luis);
        $channel = $this->channel($this->ana);
        $this->channel($this->bea);
        $ana    = '@[Ana](' . $this->ana->getChatPublicId() . ')';
        $first  = $chat->send($this->luis, $direct, 'hi ' . $ana);
        $second = $chat->send($this->bea, $channel, 'look ' . $ana . ' https://example.test/x');
        $chat->send($this->bea, $channel, 'no mention');
        $third = $chat->send($this->luis, $direct, 'again ' . $ana);
        $this->age([$first, $second, $third]);

        // personal: the direct conversation only (the Acme channel belongs to org:acme), newest first.
        $personal = $this->ok('GET', self::API . '/mentions', 'ana-read');
        self::assertTrue($personal['ok']);
        self::assertSame([$third->getUuid(), $first->getUuid()], $this->uuids($personal));
        self::assertNull($personal['nextCursor']);
        $row = $personal['mentions'][0];
        self::assertSame(['id', 'unread', 'createdAt', 'readAt', 'conversation', 'message'], array_keys($row));
        self::assertTrue($row['unread']);
        self::assertNull($row['readAt']);
        self::assertSame($direct->getUuid(), $row['conversation']['uuid']);
        self::assertSame('Luis', $row['conversation']['title']);
        self::assertFalse($row['conversation']['archived']);
        self::assertTrue($row['message']['mentionsMe']);
        self::assertSame('tokens/1', $row['message']['body']['format']);

        // org:acme: both, a page at a time.
        $page = $this->ok('GET', self::API . '/mentions?limit=2', 'ana-read', 'org:acme');
        self::assertSame([$third->getUuid(), $second->getUuid()], $this->uuids($page));
        self::assertSame('#Acme', $page['mentions'][1]['conversation']['title']);
        $cursor = $page['nextCursor'];
        self::assertIsString($cursor);
        $next = $this->ok('GET', self::API . '/mentions?limit=2&cursor=' . $cursor, 'ana-read', 'org:acme');
        self::assertSame([$first->getUuid()], $this->uuids($next));
        self::assertNull($next['nextCursor']);

        // Read: the mentions of a read conversation leave ?unread=1 and carry readAt.
        $this->ok('POST', self::API . '/conversations/' . $direct->getUuid() . '/read', 'ana-read', 'personal', '{"messageId":' . $third->getId() . '}');
        self::assertSame([$second->getUuid()], $this->uuids($this->ok('GET', self::API . '/mentions?unread=1', 'ana-read', 'org:acme')));
        $read = $this->ok('GET', self::API . '/mentions', 'ana-read')['mentions'][0];
        self::assertFalse($read['unread']);
        self::assertIsString($read['readAt']);

        // A deleted message, a hidden conversation and a channel Ana left are not listed.
        $chat->delete($this->luis, $this->em->find(ChatMessage::class, $third->getId()) ?? self::fail('message'));
        self::assertSame([$first->getUuid()], $this->uuids($this->ok('GET', self::API . '/mentions', 'ana-read')));
        $this->contexts()->hidden = [$direct->getUuid()];
        self::assertSame([$second->getUuid()], $this->uuids($this->ok('GET', self::API . '/mentions', 'ana-read', 'org:acme')));
        $this->contexts()->hidden = [];
        $this->rename($this->ana, 'Stranger Ana', $channel);
        self::assertSame([$first->getUuid()], $this->uuids($this->ok('GET', self::API . '/mentions', 'ana-read', 'org:acme')));

        // Luis never sees Ana's mentions.
        self::assertSame([], $this->ok('GET', self::API . '/mentions', 'luis-read')['mentions']);
    }

    public function testThreadRepliesStayOutWhileThreadsAreOffAndCursorsAreChecked(): void
    {
        $chat   = $this->get(ChatService::class);
        $direct = $chat->openDirect($this->ana, $this->luis);
        $root   = $chat->send($this->luis, $direct, 'root');
        $reply  = $chat->send($this->luis, $direct, 'reply @[Ana](' . $this->ana->getChatPublicId() . ')');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET thread_root_id = ? WHERE id = ?', [$root->getId(), $reply->getId()]);
        $this->em->clear();
        self::assertSame([], $this->ok('GET', self::API . '/mentions', 'ana-read')['mentions']);

        foreach (['', 'junk!', str_repeat('a', 65), $this->cursor('v1.2026-11-29T10:00:00.1'), $this->cursor('m1.2026-02-30T10:00:00.1'), $this->cursor('m1.2026-11-29T10:00:00.0')] as $bad) {
            self::assertError($this->call('GET', self::API . '/mentions?cursor=' . $bad, 'ana-read'), 400, 'invalid_cursor');
        }
        self::assertSame([], $this->ok('GET', self::API . '/mentions?cursor=' . $this->cursor('m1.2026-11-29T10:00:00.1'), 'ana-read')['mentions']);
        self::assertError($this->call('GET', self::API . '/mentions?limit=101', 'ana-read'), 400, 'invalid_limit');
        self::assertError($this->call('GET', self::API . '/mentions'), 401, 'invalid_token');
    }

    private function channel(TestUser $user): ChatConversation
    {
        return $this->get(ChatService::class)->openChannel($user, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
    }

    /**
     * Gives the messages' mentions distinct times, oldest first (seconds are the cursor's precision).
     *
     * @param list<ChatMessage> $messages
     */
    private function age(array $messages): void
    {
        foreach ($messages as $i => $message) {
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message_mention SET created_at = ? WHERE message_id = ?', ['2026-11-29 10:0' . $i . ':00', $message->getId()]);
        }
        $this->reload();
    }

    /**
     * Renames a person (the channel provider refuses `Stranger …`: they left the project), in the database and in the
     * instance the host's directory answers, and drops the cached recipients (as a host does when it revokes access).
     */
    private function rename(TestUser $user, string $name, ChatConversation $channel): void
    {
        $this->em->getConnection()->executeStatement('UPDATE test_user SET name = ? WHERE id = ?', [$name, $user->getId()]);
        $this->reload();
        $found = $this->get(ChatDirectoryInterface::class)->findByPublicId($user->getChatPublicId());
        if ($found instanceof TestUser) {
            (new ReflectionProperty(TestUser::class, 'name'))->setValue($found, $name);
        }
        $this->get(ChatRecipients::class)->forget($channel);
    }

    /** Forgets every managed row, so the next requests read the database (the people included). */
    private function reload(): void
    {
        $this->em->clear();
        $this->ana  = $this->em->find(TestUser::class, $this->ana->getId()) ?? self::fail('ana');
        $this->luis = $this->em->find(TestUser::class, $this->luis->getId()) ?? self::fail('luis');
        $this->bea  = $this->em->find(TestUser::class, $this->bea->getId()) ?? self::fail('bea');
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<string>
     */
    private function uuids(array $page): array
    {
        $uuids = [];
        foreach ($page['mentions'] as $row) {
            assert(is_string($row['message']['uuid']));
            $uuids[] = $row['message']['uuid'];
        }

        return $uuids;
    }

    private function cursor(string $decoded): string
    {
        return rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=');
    }
}
