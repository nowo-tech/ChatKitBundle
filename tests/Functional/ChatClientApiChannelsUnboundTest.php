<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;

use function array_column;
use function array_replace_recursive;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (spec 010): a deployment without a client context policy serves unbound tokens only (no context): every scope
 * of the caller is offered, and a create without `scope` lands in the policy's default scope, else in the caller's
 * only scope.
 */
final class ChatClientApiChannelsUnboundTest extends ChannelTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(['profiles' => ['default' => [
            'realtime_events' => 'ids',
            'client_api'      => [
                'principal_resolver' => TestClientPrincipalResolver::class,
                'writes'             => true,
                'limits'             => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000],
            ],
            'limits' => ['reads_per_minute' => 100_000, 'actions_per_minute' => 100_000, 'send_per_minute' => 100_000],
        ]]], self::channelsConfig());
    }

    public function testWithoutAContextEveryScopeIsOfferedAndCreateNeedsNoScope(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);

        $me = $this->ok('GET', '/api/chat/v1/me', 'ana-rw', null);
        self::assertNull($me['context']);
        self::assertTrue($me['features']['channelCreate']);
        self::assertSame([TestChannelPolicy::SCOPE], array_column($this->ok('GET', '/api/chat/v1/channels/scopes', 'ana-rw', null)['scopes'], 'key'));

        $created = $this->call('POST', '/api/chat/v1/channels', 'ana-rw', null, json_encode(['name' => 'Unbound'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'u-1']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $channel = self::decode($created)['channel'];
        self::assertSame(TestChannelPolicy::SCOPE, $channel['scope']);

        $explicit = $this->call('POST', '/api/chat/v1/channels', 'ana-rw', null, json_encode(['name' => 'Explicit', 'scope' => TestChannelPolicy::SCOPE], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'u-2']);
        self::assertSame(201, $explicit->getStatusCode(), (string) $explicit->getContent());
        self::assertSame('admin', $this->ok('GET', '/api/chat/v1/channels/' . $channel['uuid'], 'ana-rw', null)['channel']['myRole']);
    }
}
