<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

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
 * 2.45 (C6, C7, C1): a history row is never edited (`409 history_immutable`) nor a "mark unread" target (`409
 * history_not_markable`) in the web and client APIs; payloads carry `sortKey` and `history`; the snapshot routes.
 */
final class ChatHistoryApiTest extends ChannelTestCase
{
    use ClientApiCalls;

    private KernelBrowser $client;

    private string $csrf = '';

    /**
     * On the CI database matrix too (filter `ChatHistoryApi`).
     */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]), self::channelsConfig());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testHistoryRowsAreNeitherEditedNorMarkedUnread(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        foreach ([$ana, $luis] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
        }
        $this->tokens()->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $this->tokens()->grant('luis-rw', $luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $chat    = $this->get(ChatService::class);
        $old     = $chat->send($ana, $channel->getConversation(), 'from the old tool');
        $live    = $chat->send($ana, $channel->getConversation(), 'typed here');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET history = ? WHERE id = ?', [true, $old->getId()], ['boolean', 'integer']);
        $this->em->clear();
        $conversation = $channel->getConversation()->getUuid();
        $base         = '/conversations/' . $conversation . '/messages/';

        // Web API.
        $this->login($ana);
        $rows   = $this->web('GET', '/chat/api/conversations/' . $conversation . '/messages')['messages'];
        $byUuid = array_column($rows, null, 'uuid');
        self::assertTrue($byUuid[$old->getUuid()]['history']);
        self::assertFalse($byUuid[$live->getUuid()]['history']);
        self::assertIsInt($byUuid[$live->getUuid()]['sortKey']);
        self::assertSame('history_immutable', $this->web('PATCH', '/chat/api' . $base . $old->getUuid(), ['body' => 'changed'], 409)['error']);
        self::assertStringContainsString('typed here, edited', $this->web('PATCH', '/chat/api' . $base . $live->getUuid(), ['body' => 'typed here, edited'])['message']['html']);
        self::assertSame('not_found', $this->web('PATCH', '/chat/api' . $base . '0190a1b2-0000-7000-8000-000000000000', ['body' => 'x'], 404)['error']);
        $this->login($luis);
        self::assertSame('history_not_markable', $this->web('POST', '/chat/api' . $base . $old->getUuid() . '/unread', [], 409)['error']);
        $this->web('POST', '/chat/api' . $base . $live->getUuid() . '/unread', []);

        // Client API.
        self::assertError($this->call('PATCH', '/api/chat/v1' . $base . $old->getUuid(), 'ana-rw', 'org:acme', json_encode(['text' => 'changed'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'edit-1']), 409, 'history_immutable');
        self::assertError($this->call('PATCH', '/api/chat/v1' . $base . $old->getUuid(), 'luis-rw', 'org:acme', json_encode(['text' => 'changed'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'edit-2']), 409, 'history_immutable');
        self::assertError($this->call('POST', '/api/chat/v1' . $base . $old->getUuid() . '/unread', 'luis-rw', 'org:acme'), 409, 'history_not_markable');
        self::assertTrue($this->ok('POST', '/api/chat/v1' . $base . $live->getUuid() . '/unread', 'luis-rw', 'org:acme')['ok']);
        $client = array_column($this->ok('GET', '/api/chat/v1/conversations/' . $conversation . '/messages', 'luis-rw', 'org:acme')['messages'], null, 'uuid');
        self::assertSame([true, false], [$client[$old->getUuid()]['history'], $client[$live->getUuid()]['history']]);
        self::assertLessThan($client[$live->getUuid()]['sortKey'], $client[$old->getUuid()]['sortKey']);
    }

    public function testTheSnapshotRoutes(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public);
        $this->login($ana);
        $base = '/chat/api/channels/' . $channel->getUuid() . '/history';
        self::assertSame(['snapshots' => []], $this->web('GET', $base));
        self::assertSame('not_found', $this->web('POST', $base . '/0190a1b2-0000-7000-8000-000000000000/restore', [], 404)['error']);
        self::assertSame('not_found', $this->web('GET', '/chat/api/channels/0190a1b2-0000-7000-8000-000000000000/history', null, 404)['error']);
        $this->client->request('POST', $base . '/0190a1b2-0000-7000-8000-000000000000/restore', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'CSRF');
    }

    private function login(TestUser $user): void
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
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
