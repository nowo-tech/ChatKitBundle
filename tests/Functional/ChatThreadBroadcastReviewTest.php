<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_diff;
use function array_filter;
use function array_values;
use function assert;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;

/**
 * 2.42 (spec 027, audit ZPN): files on the web reply route, files refused to reply-only members (also their old
 * drafts), a replayed key before the rights checks, a support conversation over HTTP, the feature withheld by the
 * host's policy, paging across both timeline branches, the notification preview flag, the root's edit and delete
 * published again to its broadcast lines, and purge / export counting a broadcast reply once.
 */
final class ChatThreadBroadcastReviewTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private KernelBrowser $client;

    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'feature_policy' => TestClientFeaturePolicy::class, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class],
            'message_menu' => ['threads' => ['enabled' => true]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testFilesOnTheWebReplyRouteAndReplyOnlyMembersWithOldDrafts(): void
    {
        $ana           = $this->user('Ana');
        $rob           = $this->user('Rob');
        [$room, $root] = $this->room([$ana, $rob], 'Logs?');
        $base          = $this->base($room, $root);

        // Web: a reply with a clean file, also sent to the channel.
        $file  = $this->clean($ana, $room, 'log one');
        $csrf  = $this->login($ana)['csrf'];
        $reply = $this->keyed($base . '/thread', $csrf, 'f-1', 201, ['body' => '', 'attachments' => [$file], 'broadcast' => true]);
        self::assertTrue($reply['message']['threadBroadcast']);
        self::assertCount(1, $reply['message']['attachments']);

        // Rob uploads drafts while he may post, then the channel makes him reply-only.
        $webDraft = $this->clean($rob, $room, 'old draft');
        $apiDraft = $this->clean($rob, $room, 'old draft 2');
        $this->rename($rob, 'Replier Rob');
        $csrf   = $this->login($rob)['csrf'];
        $before = $this->messageCount();
        self::assertSame('read_only', $this->keyed($base . '/thread', $csrf, 'f-2', 403, ['body' => 'see file', 'attachments' => [$webDraft]])['error']);
        $this->keyed($base . '/thread', $csrf, 'f-3', 201, ['body' => 'text only']);
        $this->acme($rob);
        $this->tokens()->grant('rob', $this->fresh($rob), self::RW);
        $url = self::API . '/conversations/' . $room->getUuid() . '/messages/' . $root->getUuid() . '/thread';
        self::assertError($this->write($url, 'rob', ['text' => 'see file', 'attachments' => [$apiDraft]], 'f-4', 'org:acme'), 403, 'read_only');
        self::assertSame(201, $this->write($url, 'rob', ['text' => 'text only'], 'f-5', 'org:acme')->getStatusCode());
        self::assertSame($before + 2, $this->messageCount());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_attachment WHERE uuid IN (?, ?) AND message_id IS NOT NULL', [$webDraft, $apiDraft]));
    }

    public function testAReplayedKeyAnswersBeforeTheRightsChecks(): void
    {
        $ana           = $this->user('Ana');
        $rob           = $this->user('Rob');
        [$room, $root] = $this->room([$ana, $rob], 'Plan?');
        $base          = $this->base($room, $root);
        $first         = $this->keyed($base . '/thread', $this->login($rob)['csrf'], 'k-1', 201, ['body' => 'loud', 'broadcast' => true]);
        $this->acme($rob);
        $this->tokens()->grant('rob', $this->fresh($rob), self::RW);
        $url      = self::API . '/conversations/' . $room->getUuid() . '/messages/' . $root->getUuid() . '/thread';
        $apiFirst = self::decode($this->write($url, 'rob', ['text' => 'api loud', 'broadcast' => true], 'k-2', 'org:acme'));

        // He may no longer post: the retries replay, a new key is refused.
        $this->rename($rob, 'Replier Rob');
        $csrf = $this->login($rob)['csrf'];
        self::assertSame($first['message']['uuid'], $this->keyed($base . '/thread', $csrf, 'k-1', 200, ['body' => 'loud', 'broadcast' => true])['message']['uuid']);
        $this->keyed($base . '/thread', $csrf, 'k-3', 422, ['body' => 'loud again', 'broadcast' => true]);
        $this->tokens()->grant('rob2', $this->fresh($rob), self::RW);
        $replay = $this->write($url, 'rob2', ['text' => 'api loud', 'broadcast' => true], 'k-2', 'org:acme');
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getContent());
        self::assertSame($apiFirst['message']['uuid'], self::decode($replay)['message']['uuid']);
        self::assertError($this->write($url, 'rob2', ['text' => 'api again', 'broadcast' => true], 'k-4', 'org:acme'), 422, 'broadcast_not_allowed');
    }

    public function testASupportConversationRefusesTheFlagOverHttp(): void
    {
        $customer = $this->user('Carla');
        $chat     = $this->get(ChatService::class);
        $ticket   = $chat->openSupport($customer);
        $root     = $chat->send($customer, $ticket, 'Help');
        $csrf     = $this->login($customer)['csrf'];
        $this->client->request(Request::METHOD_GET, $this->base($ticket, $root) . '/thread');
        self::assertFalse($this->body()['canBroadcast']);
        $before = $this->messageCount();
        self::assertSame('broadcast_not_allowed', $this->keyed($this->base($ticket, $root) . '/thread', $csrf, 's-1', 422, ['body' => 'x', 'broadcast' => true])['error']);
        self::assertSame($before, $this->messageCount());
    }

    public function testAHostFeaturePolicyWithholdsTheFeature(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->tokens()->grant('ana', $ana, self::RW);
        $chat                                              = $this->get(ChatService::class);
        $dm                                                = $chat->openDirect($ana, $luis);
        $root                                              = $chat->send($luis, $dm, 'Lunch?');
        $url                                               = self::API . '/conversations/' . $dm->getUuid() . '/messages/' . $root->getUuid() . '/thread';
        $this->get(TestClientFeaturePolicy::class)->answer = new ChatClientFeatures(array_values(array_diff(ChatClientFeatures::FEATURES, ['threadBroadcast'])));

        self::assertFalse($this->ok('GET', self::API . '/me', 'ana')['features']['threadBroadcast']);
        self::assertFalse($this->ok('GET', $url, 'ana')['canBroadcast']);
        $before = $this->messageCount();
        self::assertError($this->write($url, 'ana', ['text' => 'x', 'broadcast' => true], 'p-1'), 403, 'feature_unavailable', ['feature' => 'threadBroadcast']);
        self::assertSame($before, $this->messageCount());
        self::assertSame(201, $this->write($url, 'ana', ['text' => 'x'], 'p-2')->getStatusCode());
    }

    public function testPagesRunAcrossBothTimelineBranches(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $threads = $this->get(ChatThreads::class);
        $dm      = $chat->openDirect($ana, $luis);
        // Timeline: r1, b1, t2, b2, t3, b3 (p* are plain replies, never in it).
        $r1 = $chat->send($ana, $dm, 'r1');
        $b1 = $threads->reply($luis, $r1, 'b1', 'g-1', broadcast: true)[0];
        $threads->reply($luis, $r1, 'p1', 'g-2');
        $t2 = $chat->send($ana, $dm, 't2');
        $b2 = $threads->reply($luis, $r1, 'b2', 'g-3', broadcast: true)[0];
        $threads->reply($ana, $r1, 'p2', 'g-4');
        $t3    = $chat->send($ana, $dm, 't3');
        $b3    = $threads->reply($ana, $r1, 'b3', 'g-5', broadcast: true)[0];
        $order = [$r1->getUuid(), $b1->getUuid(), $t2->getUuid(), $b2->getUuid(), $t3->getUuid(), $b3->getUuid()];
        $this->tokens()->grant('ana', $this->fresh($ana), self::RW);
        $url = self::API . '/conversations/' . $dm->getUuid() . '/messages';

        $newest = $this->ok('GET', $url . '?limit=2', 'ana');
        self::assertSame([$t3->getUuid(), $b3->getUuid()], array_column($newest['messages'], 'uuid'));
        self::assertTrue($newest['hasMore']);
        $older = $this->ok('GET', $url . '?limit=2&before=' . $t3->getId(), 'ana');
        self::assertSame([$t2->getUuid(), $b2->getUuid()], array_column($older['messages'], 'uuid'));
        self::assertTrue($older['hasMore']);
        $oldest = $this->ok('GET', $url . '?limit=2&before=' . $t2->getId(), 'ana');
        self::assertSame([$r1->getUuid(), $b1->getUuid()], array_column($oldest['messages'], 'uuid'));
        self::assertFalse($oldest['hasMore']);
        $after = $this->ok('GET', $url . '?limit=3&after=' . $b1->getId(), 'ana');
        self::assertSame([$t2->getUuid(), $b2->getUuid(), $t3->getUuid()], array_column($after['messages'], 'uuid'));
        self::assertTrue($after['hasMore']);
        self::assertSame($order, array_column($this->ok('GET', $url . '?limit=100', 'ana')['messages'], 'uuid'));
    }

    public function testThePreviewFlagAndTheRootPublishedAgain(): void
    {
        $ana           = $this->user('Ana');
        $luis          = $this->user('Luis');
        [$room, $root] = $this->room([$ana, $luis], 'Deploy at five?');
        $threads       = $this->get(ChatThreads::class);
        [$loud]        = $threads->reply($luis, $root, 'yes', 'n-1', broadcast: true);
        [$quiet]       = $threads->reply($luis, $root, 'ok', 'n-2');
        $this->acme($ana);
        $this->tokens()->grant('ana', $ana, self::RW);
        $preview = $this->ok('GET', self::API . '/notifications/preview/' . $loud->getUuid() . '?level=none', 'ana', 'org:acme');
        self::assertTrue($preview['threadBroadcast']);
        self::assertArrayNotHasKey('threadContext', $preview);
        self::assertArrayNotHasKey('threadBroadcast', $this->ok('GET', self::API . '/notifications/preview/' . $quiet->getUuid() . '?level=text', 'ana', 'org:acme'));

        // The root edited: its broadcast line is published again with the new excerpt (the plain reply is not).
        $chat                = $this->get(ChatService::class);
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $chat->edit($this->fresh($root), 'Deploy at six?');
        $lines = $this->updated($realtime, $loud->getUuid());
        self::assertCount(1, $lines);
        self::assertTrue($lines[0]['payload']['threadBroadcast']);
        self::assertSame([], $this->updated($realtime, $quiet->getUuid()));
        $line = self::API . '/conversations/' . $room->getUuid() . '/messages/' . $loud->getUuid();
        self::assertSame('Deploy at six?', $this->ok('GET', $line, 'ana', 'org:acme')['message']['threadContext']['excerpt']);

        // Deleted: published again with no excerpt.
        $realtime->published = [];
        $chat->delete($this->fresh($ana), $this->fresh($root));
        self::assertCount(1, $this->updated($realtime, $loud->getUuid()));
        $context = $this->ok('GET', $line, 'ana', 'org:acme')['message']['threadContext'];
        self::assertTrue($context['deleted']);
        self::assertNull($context['excerpt']);
    }

    public function testExportAndPurgeCountABroadcastReplyOnce(): void
    {
        $ana           = $this->user('Ana');
        $luis          = $this->user('Luis');
        [$room, $root] = $this->room([$ana, $luis], 'Root');
        $this->get(ChatThreads::class)->reply($luis, $root, 'loud', 'e-1', broadcast: true);
        $this->get(ChatThreads::class)->reply($luis, $root, 'quiet', 'e-2');
        self::assertSame(3, $this->messageCount());
        self::assertCount(2, $this->get(ChatPersonalData::class)->export($this->fresh($luis))['messages']);
        self::assertTrue($this->get(ChatMessagingInterface::class)->deleteConversation($room->getUuid()));
        self::assertSame(0, $this->messageCount());
    }

    /**
     * @param list<TestUser> $members The first one writes the root
     *
     * @return array{ChatConversation, ChatMessage}
     */
    private function room(array $members, string $text): array
    {
        $chat = $this->get(ChatService::class);
        $room = null;
        foreach ($members as $member) {
            $room = $chat->openChannel($member, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        }
        assert($room instanceof ChatConversation);

        return [$room, $chat->send($this->fresh($members[0]), $this->fresh($room), $text)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function updated(RecordingRealtime $realtime, string $uuid): array
    {
        return array_values(array_filter($realtime->published, static fn (array $event): bool => $event['payload']['type'] === 'message_updated' && ($event['payload']['messageUuid'] ?? null) === $uuid));
    }

    private function clean(TestUser $user, ChatConversation $conversation, string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-bcast-');
        file_put_contents($path, $bytes);
        $uuid = $this->get(ChatAttachments::class)->upload($this->fresh($user), $conversation->getUuid(), $path, 'f.txt')->uuid;
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }

    private function acme(TestUser $user): void
    {
        $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
    }

    private function rename(TestUser $user, string $name): void
    {
        $this->em->getConnection()->executeStatement('UPDATE test_user SET name = ? WHERE id = ?', [$name, $user->getId()]);
        $this->em->clear();
        $cache = $this->kernel->getContainer()->get('cache.app');
        assert($cache instanceof CacheItemPoolInterface);
        $cache->clear();
    }

    private function base(ChatConversation $conversation, ChatMessage $message): string
    {
        return '/chat/api/conversations/' . $conversation->getUuid() . '/messages/' . $message->getUuid();
    }

    private function messageCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');
    }

    /**
     * @template T of ChatConversation|ChatMessage|TestUser
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(ChatConversation|ChatMessage|TestUser $entity): ChatConversation|ChatMessage|TestUser
    {
        $managed = $this->em->find($entity::class, $entity->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @return array<string, mixed>
     */
    private function login(TestUser $user): array
    {
        $this->em->clear();
        $this->client->loginUser($this->fresh($user));
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function keyed(string $url, string $csrf, string $key, int $status, array $body): array
    {
        $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key], content: json_encode($body, JSON_THROW_ON_ERROR));
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), $url . ': ' . $this->client->getResponse()->getContent());

        return $this->body();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(string $uri, string $token, array $body, string $key, string $context = 'personal'): Response
    {
        return $this->call('POST', $uri, $token, $context, json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }
}
