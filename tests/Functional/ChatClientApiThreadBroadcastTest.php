<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.42 (spec 027): `broadcast` on the client API's thread reply — the feature, `canBroadcast`, the flag's type, the
 * timeline row with its context, and the 2.41 shape for a plain reply.
 */
final class ChatClientApiThreadBroadcastTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    /** 2.42: the two timeline branches (UNION ALL) run on MySQL, MariaDB and PostgreSQL in the database matrix. */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'message_menu' => ['threads' => ['enabled' => true, 'broadcast' => $this->name() !== 'testOffTheFlagIsRefused']],
        ]);
    }

    public function testABroadcastReplyThroughTheClientApi(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->tokens()->grant('ana', $ana, self::RW);
        $this->tokens()->grant('luis', $luis, self::RW);
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $root = $chat->send($luis, $dm, 'Lunch?');
        $url  = $this->messages($dm) . '/' . $root->getUuid() . '/thread';

        self::assertTrue($this->ok('GET', self::API . '/me', 'ana')['features']['threadBroadcast']);
        self::assertTrue($this->ok('GET', $url, 'ana')['canBroadcast']);
        self::assertError($this->write($url, 'ana', ['text' => 'x', 'broadcast' => 1], 'k-0'), 422, 'invalid_broadcast');

        $reply = $this->write($url, 'ana', ['text' => 'Yes!', 'broadcast' => true], 'k-1');
        self::assertSame(201, $reply->getStatusCode(), (string) $reply->getContent());
        $data = self::decode($reply);
        self::assertTrue($data['message']['threadBroadcast']);
        self::assertSame($root->getUuid(), $data['message']['threadContext']['rootUuid']);
        self::assertSame('Lunch?', $data['message']['threadContext']['excerpt']);
        self::assertError($this->write($url, 'ana', ['text' => 'Yes!'], 'k-1'), 422, 'idempotency_mismatch');
        $plain = self::decode($this->write($url, 'ana', ['text' => 'quiet', 'broadcast' => false], 'k-2'));
        self::assertArrayNotHasKey('threadBroadcast', $plain['message']);
        self::assertArrayNotHasKey('threadContext', $plain['message']);

        $timeline = $this->ok('GET', $this->messages($dm), 'luis')['messages'];
        self::assertSame([$root->getUuid(), $data['message']['uuid']], array_column($timeline, 'uuid'));
        self::assertTrue($timeline[1]['threadBroadcast']);
    }

    public function testOffTheFlagIsRefused(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->tokens()->grant('ana', $ana, self::RW);
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $root = $chat->send($luis, $dm, 'Lunch?');
        $url  = $this->messages($dm) . '/' . $root->getUuid() . '/thread';
        self::assertFalse($this->ok('GET', self::API . '/me', 'ana')['features']['threadBroadcast']);
        self::assertFalse($this->ok('GET', $url, 'ana')['canBroadcast']);
        // The option off: refused like the web route, nothing written.
        self::assertError($this->write($url, 'ana', ['text' => 'x', 'broadcast' => true], 'k-1'), 422, 'broadcast_not_allowed');
        self::assertSame(201, $this->write($url, 'ana', ['text' => 'x', 'broadcast' => false], 'k-2')->getStatusCode());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(string $uri, string $token, array $body, string $key): Response
    {
        return $this->call('POST', $uri, $token, 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    private function messages(ChatConversation $conversation): string
    {
        return self::API . '/conversations/' . $conversation->getUuid() . '/messages';
    }
}
