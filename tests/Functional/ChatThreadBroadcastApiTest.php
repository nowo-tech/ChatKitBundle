<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_filter;
use function array_values;
use function assert;
use function count;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.42 (spec 027): "Also send to #channel" through the web API — one message in its thread and in the timeline (with
 * the per-reader context), counted once, out of the timeline once deleted, the refusals (flag type, reply-only members,
 * the option off), the idempotency fingerprint, the realtime payload, search and the personal-data export.
 */
final class ChatThreadBroadcastApiTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    /** 2.42: the two timeline branches (UNION ALL) run on MySQL, MariaDB and PostgreSQL in the database matrix. */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'search'       => ['enabled' => true],
            'message_menu' => ['threads' => ['enabled' => true, 'broadcast' => $this->name() !== 'testTheOptionOffRefusesTheFlag']],
        ]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testABroadcastReplyIsOneMessageInTheThreadAndTheTimeline(): void
    {
        $ana           = $this->user('Ana');
        $luis          = $this->user('Luis');
        $bea           = $this->user('Bea');
        [$room, $root] = $this->room([$ana, $luis, $bea], 'Deploy at five?');
        $base          = $this->base($room, $root);

        // The menu offers it; the thread says the viewer may.
        $config = $this->login($luis);
        self::assertTrue($config['menu']['threadBroadcast']);
        $this->client->request(Request::METHOD_GET, $base . '/thread');
        self::assertTrue($this->decode()['canBroadcast']);

        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $csrf                = $config['csrf'];
        $this->keyed($base . '/thread', $csrf, 'b-0', 422, ['body' => 'x', 'broadcast' => 'yes']);
        $reply = $this->keyed($base . '/thread', $csrf, 'b-1', 201, ['body' => 'Yes, ship it', 'broadcast' => true]);
        self::assertTrue($reply['message']['threadBroadcast']);
        self::assertSame($root->getUuid(), $reply['message']['threadRootUuid']);
        self::assertSame(['rootUuid' => $root->getUuid(), 'author' => ['name' => 'Ana', 'publicId' => $ana->getChatPublicId()], 'excerpt' => 'Deploy at five?', 'deleted' => false], $reply['message']['threadContext']);
        self::assertSame(1, $reply['root']['thread']['count']);
        // The same key and flag replay it; the same key without the flag is another request.
        self::assertSame($reply['message']['uuid'], $this->keyed($base . '/thread', $csrf, 'b-1', 200, ['body' => 'Yes, ship it', 'broadcast' => true])['message']['uuid']);
        $this->keyed($base . '/thread', $csrf, 'b-1', 422, ['body' => 'Yes, ship it']);
        // A plain reply stays in the thread.
        $plain = $this->keyed($base . '/thread', $csrf, 'b-2', 201, ['body' => 'only here']);
        self::assertArrayNotHasKey('threadBroadcast', $plain['message']);

        // One realtime message per reply; the broadcast one goes to every member's topic.
        $messages = array_values(array_filter($realtime->published, static fn (array $e): bool => $e['payload']['type'] === 'message'));
        self::assertCount(2, $messages);
        self::assertTrue($messages[0]['payload']['message']['threadBroadcast']);
        self::assertGreaterThanOrEqual(3, count($messages[0]['topics']));

        // Ana's timeline: the root and the broadcast reply (with its context), not the plain one; one unread.
        $this->login($ana);
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $room->getUuid() . '/messages');
        $page = $this->decode();
        self::assertSame([$root->getUuid(), $reply['message']['uuid']], array_column($page['messages'], 'uuid'));
        self::assertSame('Deploy at five?', $page['messages'][1]['threadContext']['excerpt']);
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations');
        self::assertSame(1, $this->decode()['unreadTotal']);
        // The thread holds both replies.
        $this->client->request(Request::METHOD_GET, $base . '/thread');
        self::assertSame([$reply['message']['uuid'], $plain['message']['uuid']], array_column($this->decode()['replies'], 'uuid'));

        // Search: one hit, marked.
        $search = $this->get(ChatMessageSearch::class);
        $hits   = $search->search($this->fresh($ana), $search->query('ship'));
        self::assertCount(1, $hits->hits);
        self::assertTrue($hits->hits[0]->threadBroadcast);

        // Never pinned.
        try {
            $this->get(ChatService::class)->pin($this->fresh($ana), $this->message($reply['message']['uuid']), true);
            self::fail('a broadcast reply is pinned');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('not_pinnable', $exception->getMessage());
        }

        // The export marks it once.
        $export = $this->get(ChatPersonalData::class)->export($this->fresh($luis));
        $marked = array_values(array_filter($export['messages'], static fn (array $row): bool => ($row['thread_broadcast'] ?? null) === 'true'));
        self::assertCount(1, $marked);
        self::assertSame('Yes, ship it', $marked[0]['text']);

        // Deleted: out of the timeline, a tombstone in the thread.
        $this->get(ChatService::class)->delete($this->fresh($luis), $this->message($reply['message']['uuid']));
        $this->login($ana);
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $room->getUuid() . '/messages');
        self::assertSame([$root->getUuid()], array_column($this->decode()['messages'], 'uuid'));
        $this->client->request(Request::METHOD_GET, $base . '/thread');
        $replies = $this->decode()['replies'];
        self::assertTrue($replies[0]['deleted']);
        self::assertArrayNotHasKey('threadContext', $replies[0]);
    }

    public function testReplyOnlyMembersReplyButNeverBroadcast(): void
    {
        $ana           = $this->user('Ana');
        $replier       = $this->user('Replier Rob');
        [$room, $root] = $this->room([$ana, $replier], 'Question');
        $base          = $this->base($room, $root);

        $csrf = $this->login($replier)['csrf'];
        $this->client->request(Request::METHOD_GET, $base . '/thread');
        self::assertFalse($this->decode()['canBroadcast']);
        $before = $this->messageCount();
        $this->keyed($base . '/thread', $csrf, 'r-1', 422, ['body' => 'loud', 'broadcast' => true]);
        self::assertSame($before, $this->messageCount());
        $this->keyed($base . '/thread', $csrf, 'r-2', 201, ['body' => 'quiet']);
        self::assertSame($before + 1, $this->messageCount());
        // Posting in the channel is still refused.
        self::assertFalse($this->get(ChatMessagingInterface::class)->can($this->fresh($replier), $room->getUuid(), ChatMessagingInterface::THREAD_BROADCAST, $root->getUuid()));
        self::assertTrue($this->get(ChatMessagingInterface::class)->can($this->fresh($ana), $room->getUuid(), ChatMessagingInterface::THREAD_BROADCAST, $root->getUuid()));
    }

    public function testADirectConversationBroadcastsAndARootWithAReferenceHasNoExcerpt(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($ana, $luis);
        $root    = $chat->send($ana, $dm, 'See #[Deploy the API](task:1)');
        [$reply] = $this->get(ChatThreads::class)->reply($luis, $root, 'on it', 'd-1', broadcast: true);
        self::assertTrue($reply->isThreadBroadcast());

        $this->login($ana);
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $dm->getUuid() . '/messages');
        $lines = $this->decode()['messages'];
        self::assertSame([$root->getUuid(), $reply->getUuid()], array_column($lines, 'uuid'));
        self::assertNull($lines[1]['threadContext']['excerpt']);
        self::assertSame('Ana', $lines[1]['threadContext']['author']['name']);
    }

    public function testTheOptionOffRefusesTheFlag(): void
    {
        $ana           = $this->user('Ana');
        $luis          = $this->user('Luis');
        [$room, $root] = $this->room([$ana, $luis], 'Hi');
        $config        = $this->login($luis);
        self::assertFalse($config['menu']['threadBroadcast']);
        $this->client->request(Request::METHOD_GET, $this->base($room, $root) . '/thread');
        self::assertFalse($this->decode()['canBroadcast']);
        $this->keyed($this->base($room, $root) . '/thread', $config['csrf'], 'o-1', 422, ['body' => 'x', 'broadcast' => true]);
        $this->keyed($this->base($room, $root) . '/thread', $config['csrf'], 'o-2', 201, ['body' => 'x']);
        try {
            $this->get(ChatThreads::class)->reply($this->fresh($luis), $this->fresh($root), 'y', 'o-3', broadcast: true);
            self::fail('broadcast while off');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('broadcast_not_allowed', $exception->getMessage());
        }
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

    private function base(ChatConversation $conversation, ChatMessage $message): string
    {
        return '/chat/api/conversations/' . $conversation->getUuid() . '/messages/' . $message->getUuid();
    }

    private function messageCount(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(ChatMessage::class, 'm')->getQuery()->getSingleScalarResult();
    }

    private function message(string $uuid): ChatMessage
    {
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(ChatMessage::class, $message);

        return $message;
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
}
