<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_replace_recursive;
use function assert;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.40 (spec 025): the dock's delete, *Deleted channels* and restore routes (CSRF, the typed name, the codes), and a
 * deleted channel gone from every client API read (D8: the client API has no delete route yet).
 */
final class ChatChannelTrashApiTest extends ChannelTestCase
{
    use ClientApiCalls;

    private KernelBrowser $client;

    private string $csrf = '';

    /**
     * On the CI database matrix too (filter `ChatChannelTrash`).
     */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        $config = array_replace_recursive(self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'search'     => ['enabled' => true],
        ]), self::channelsConfig());
        $config['profiles']['default']['channels']['undeletable_names'] = ['general'];
        $config['profiles']['default']['channels']['trash_days']        = 14;

        return $config;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testTheDockDeletesListsAndRestoresAChannel(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->login($luis);
        $this->login($ana);
        $ops     = $this->web('POST', '/chat/api/channels', ['name' => 'Ops', 'visibility' => 'private', 'members' => ['people' => [['uuid' => $luis->getChatPublicId()]]]], 201)['channel'];
        $general = $this->web('POST', '/chat/api/channels', ['name' => 'General'], 201)['channel'];
        $base    = '/chat/api/channels/' . $ops['uuid'];
        self::assertTrue($this->web('GET', $base)['channel']['permissions']['delete']);
        self::assertFalse($this->web('GET', '/chat/api/channels/' . $general['uuid'])['channel']['permissions']['delete']);

        // CSRF, the typed name, the undeletable channel.
        $this->client->request('DELETE', $base, server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":"Ops"}');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('name_mismatch', $this->web('DELETE', $base, ['name' => 'ops'], 422)['error']);
        self::assertSame('name_mismatch', $this->web('DELETE', $base, [], 422)['error']);
        self::assertSame('channel_undeletable', $this->web('DELETE', '/chat/api/channels/' . $general['uuid'], ['name' => 'General'], 409)['error']);
        self::assertSame('not_found', $this->web('DELETE', '/chat/api/channels/0190a1b2-0000-7000-8000-000000000000', ['name' => 'Ops'], 404)['error']);

        $deleted = $this->web('DELETE', $base, ['name' => '#Ops'])['deleted'];
        self::assertSame($ops['uuid'], $deleted['uuid']);
        self::assertSame(14, (int) (new DateTimeImmutable($deleted['deletedAt']))->diff(new DateTimeImmutable($deleted['purgeAt']))->days);
        self::assertSame('not_found', $this->web('GET', $base, null, 404)['error']);
        self::assertSame('not_found', $this->web('DELETE', $base, ['name' => 'Ops'], 404)['error']);
        self::assertNotContains($ops['conversationUuid'], array_column($this->web('GET', '/chat/api/conversations')['conversations'], 'uuid'));
        self::assertSame('not_found', $this->web('POST', '/chat/api/conversations/' . $ops['conversationUuid'] . '/messages', ['body' => 'late'], 404)['error']);

        $trash = $this->web('GET', '/chat/api/channels/trash')['channels'];
        self::assertSame([$ops['uuid']], array_column($trash, 'uuid'));
        self::assertSame([], $this->web('GET', '/chat/api/channels/trash?scope=org:other')['channels']);
        $this->login($luis);
        self::assertSame([], $this->web('GET', '/chat/api/channels/trash')['channels']);
        self::assertSame('not_found', $this->web('POST', $base . '/restore', [], 404)['error']);
        $this->login($ana);
        $restored = $this->web('POST', $base . '/restore', []);
        self::assertFalse($restored['renamed']);
        self::assertSame('Ops', $restored['channel']['name']);
        self::assertSame('not_found', $this->web('POST', $base . '/restore', [], 404)['error']);
        self::assertContains($ops['conversationUuid'], array_column($this->web('GET', '/chat/api/conversations')['conversations'], 'uuid'));
    }

    public function testADeletedChannelIsGoneFromEveryClientApiRead(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        foreach ([$ana, $luis] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
        }
        $this->tokens()->grant('luis-rw', $luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $message = $this->get(ChatService::class)->send($ana, $channel->getConversation(), 'The secret plan');
        $this->get(ChatService::class)->send($ana, $channel->getConversation(), 'hi @[Luis](' . $luis->getChatPublicId() . ')');
        $uuid = $channel->getConversation()->getUuid();
        $list = $this->ok('GET', '/api/chat/v1/conversations', 'luis-rw', 'org:acme');
        self::assertContains($uuid, array_column($list['conversations'], 'uuid'));
        self::assertGreaterThan(0, $list['unreadTotal']);
        self::assertNotSame([], $this->ok('GET', '/api/chat/v1/search/messages?q=secret', 'luis-rw', 'org:acme')['messages']);
        self::assertNotSame([], $this->ok('GET', '/api/chat/v1/mentions', 'luis-rw', 'org:acme')['mentions']);

        $this->get(ChatChannelsInterface::class)->deleteChannel($ana, $channel->getUuid(), 'Ops');

        $list = $this->ok('GET', '/api/chat/v1/conversations', 'luis-rw', 'org:acme');
        self::assertNotContains($uuid, array_column($list['conversations'], 'uuid'));
        self::assertSame(0, $list['unreadTotal']);
        self::assertSame([], $this->ok('GET', '/api/chat/v1/search/messages?q=secret', 'luis-rw', 'org:acme')['messages']);
        self::assertSame([], $this->ok('GET', '/api/chat/v1/mentions', 'luis-rw', 'org:acme')['mentions']);
        foreach (['/conversations/' . $uuid, '/conversations/' . $uuid . '/messages', '/conversations/' . $uuid . '/messages/' . $message->getUuid(), '/conversations/' . $uuid . '/members', '/channels/' . $channel->getUuid()] as $path) {
            self::assertError($this->call('GET', '/api/chat/v1' . $path, 'luis-rw', 'org:acme'), 404, 'not_found');
        }
        self::assertError($this->call('POST', '/api/chat/v1/conversations/' . $uuid . '/messages', 'luis-rw', 'org:acme', json_encode(['text' => 'late'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'late-1']), 404, 'not_found');
        // D8: no delete route in the client API yet.
        self::assertSame(405, $this->call('DELETE', '/api/chat/v1/channels/' . $channel->getUuid(), 'luis-rw', 'org:acme')->getStatusCode());
    }

    private function login(TestUser $user): void
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string, channels: array{trashDays: int, endpoints: array<string, string>}} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
        self::assertSame(14, $config['channels']['trashDays']);
        self::assertSame('/chat/api/channels/trash', $config['channels']['endpoints']['trash']);
        self::assertSame('/chat/api/channels/__uuid__/restore', $config['channels']['endpoints']['restore']);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function web(string $method, string $url, ?array $body = null, int $expect = 200): array
    {
        $this->client->request($method, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'CONTENT_TYPE' => 'application/json'], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        self::assertSame($expect, $response->getStatusCode(), $method . ' ' . $url . ': ' . $response->getContent());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
