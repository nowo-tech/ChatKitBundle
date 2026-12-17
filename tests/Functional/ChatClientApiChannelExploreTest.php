<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_column;
use function array_map;
use function array_replace_recursive;
use function rawurlencode;
use function strtolower;
use function strtoupper;

/**
 * 2.21 (spec 010, Explore / join): `GET channels` and `POST channels/{key}/join` in the client API v1 — the token's
 * context, `me.features.channelExplore`, the uuid and the URL-encoded key (Q-A-11), the required Idempotency-Key, the
 * audited 404 for every channel that cannot be joined (never 403) and ChatClientApiWriteEvent `channel_join`.
 */
final class ChatClientApiChannelExploreTest extends ChannelTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]), self::channelsConfig());
    }

    public function testExploreAndJoinInTheTokensContext(): void
    {
        $ana = $this->member('Ana');
        $bea = $this->member('Bea');
        $this->tokens()->grant('bea-r', $bea);
        $ops                         = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [], [], 'On call');
        $design                      = $this->createChannel($ana, 'Design');
        $private                     = $this->createChannel($ana, 'Board', ChatChannelVisibility::Private);
        $mine                        = $this->createChannel($ana, 'Mine', ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $this->policy()->extraScopes = ['Ana' => ['org:beta'], 'Bea' => ['org:beta']];
        $this->manager()->create($ana, new ChatChannelDraft('Beta', null, ChatChannelVisibility::Public, 'org:beta'), ChatChannelOrigin::Web);

        $me = $this->ok('GET', '/api/chat/v1/me', 'Bea', 'org:acme');
        self::assertTrue($me['features']['channelExplore']);

        $page = $this->ok('GET', '/api/chat/v1/channels', 'bea-r', 'org:acme');
        self::assertSame(['Design', 'Mine', 'Ops'], array_column($page['channels'], 'name'), 'org:beta maps to no context: not listed');
        self::assertNull($page['nextCursor']);
        self::assertSame(['key' => $ops->getKey(), 'name' => 'Ops', 'description' => 'On call', 'membersCount' => 1, 'joined' => false, 'canJoin' => true], array_intersect_key($page['channels'][2], ['key' => 1, 'name' => 1, 'description' => 1, 'membersCount' => 1, 'joined' => 1, 'canJoin' => 1]));
        self::assertSame([], $this->ok('GET', '/api/chat/v1/channels', 'Bea', 'personal')['channels']);
        $first = $this->ok('GET', '/api/chat/v1/channels?limit=1&q=s', 'Bea', 'org:acme');
        self::assertSame(['Design'], array_column($first['channels'], 'name'));
        self::assertSame(['Ops'], array_column($this->ok('GET', '/api/chat/v1/channels?limit=1&q=s&cursor=' . $first['nextCursor'], 'Bea', 'org:acme')['channels'], 'name'));
        self::assertError($this->call('GET', '/api/chat/v1/channels?cursor=nope!', 'Bea', 'org:acme'), 400, 'invalid_cursor');

        $writes = [];
        $this->get(EventDispatcherInterface::class)->addListener(ChatClientApiWriteEvent::class, static function (ChatClientApiWriteEvent $event) use (&$writes): void {
            $writes[] = [$event->action, $event->conversationUuid, $event->replayed];
        });
        $join = '/api/chat/v1/channels/' . rawurlencode($ops->getKey()) . '/join';
        self::assertError($this->call('POST', $join, 'Bea', 'org:acme'), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', $join, 'bea-r', 'org:acme', null, ['Idempotency-Key' => 'j-1']), 403, 'insufficient_scope');
        $joined = $this->call('POST', $join, 'Bea', 'org:acme', null, ['Idempotency-Key' => 'j-1']);
        self::assertSame(200, $joined->getStatusCode(), (string) $joined->getContent());
        $conversation = self::decode($joined)['conversation'];
        self::assertSame($ops->getConversation()->getUuid(), $conversation['uuid']);
        self::assertSame(['uuid' => $ops->getUuid(), 'visibility' => 'public', 'archived' => false, 'myRole' => 'member'], $conversation['channel']);
        self::assertTrue($conversation['permissions']['send']);
        // Q-A-11: the uuid form; already a member: the same answer.
        $again = $this->call('POST', '/api/chat/v1/channels/' . $ops->getUuid() . '/join', 'Bea', 'org:acme', null, ['Idempotency-Key' => 'j-2']);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame($conversation['uuid'], self::decode($again)['conversation']['uuid']);
        self::assertSame([[ChatClientApiWriteEvent::CHANNEL_JOIN, $conversation['uuid'], false], [ChatClientApiWriteEvent::CHANNEL_JOIN, $conversation['uuid'], true]], $writes);
        self::assertTrue($this->ok('GET', '/api/chat/v1/channels?q=ops', 'Bea', 'org:acme')['channels'][0]['joined']);
        // The lower-case uuid (as listed) joins; an upper-case uuid is not a channel (404 below).
        $lower = $this->manager()->create($ana, new ChatChannelDraft('Lower', null, ChatChannelVisibility::Public, 'org:acme'), ChatChannelOrigin::Web)[0];
        self::assertSame(strtolower($lower->getUuid()), $lower->getUuid());
        $listed = array_column($this->ok('GET', '/api/chat/v1/channels?q=lower', 'Bea', 'org:acme')['channels'], null, 'name')['Lower'];
        self::assertSame([$lower->getUuid(), $lower->getConversation()->getUuid(), false, true], [$listed['uuid'], $listed['conversationUuid'], $listed['joined'], $listed['canJoin']]);
        self::assertSame(200, $this->call('POST', '/api/chat/v1/channels/' . $listed['uuid'] . '/join', 'Bea', 'org:acme', null, ['Idempotency-Key' => 'j-5'])->getStatusCode());
        $listed = array_column($this->ok('GET', '/api/chat/v1/channels?q=lower', 'Bea', 'org:acme')['channels'], null, 'name')['Lower'];
        self::assertSame([true, false], [$listed['joined'], $listed['canJoin']], 'canJoin is always false once joined');

        // 403/404 parity: private (not a member), archived, unknown, look-alike key, foreign context — all 404.
        $this->manager()->archive($ana, $design, true, ChatChannelOrigin::Web);
        $this->listenToDenials();
        foreach ([$private->getUuid(), $design->getUuid(), '0190a1b2-0000-7000-8000-000000000000', rawurlencode('CHATKIT:' . $ops->getUuid()), rawurlencode($ops->getKey() . ' '), 'no-such-key', strtoupper($ops->getUuid())] as $channel) {
            self::assertError($this->call('POST', '/api/chat/v1/channels/' . $channel . '/join', 'Bea', 'org:acme', null, ['Idempotency-Key' => 'j-3']), 404, 'not_found');
        }
        self::assertError($this->call('POST', $join, 'Bea', 'personal', null, ['Idempotency-Key' => 'j-4']), 404, 'not_found');
        self::assertCount(8, $this->denied, 'every 404 is audited');
        self::assertSame('Mine', $mine->getName());
    }

    public function testAJoinFromTheClientApiIsAuditedWithItsOrigin(): void
    {
        $ana = $this->member('Ana');
        $this->member('Bea');
        $ops   = $this->createChannel($ana, 'Ops');
        $heard = $this->record(ChatChannelChangedEvent::class);

        self::assertSame(200, $this->call('POST', '/api/chat/v1/channels/' . $ops->getUuid() . '/join', 'Bea', 'org:acme', null, ['Idempotency-Key' => 'a-1'])->getStatusCode());
        self::assertSame([ChatChannelOrigin::ClientApi], array_map(static fn (ChatChannelChangedEvent $event): ChatChannelOrigin => $event->origin, $heard->events));
    }

    private function member(string $name): TestUser
    {
        $user                                                    = $this->user($name);
        $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
        $this->tokens()->grant($name, $user, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);

        return $user;
    }
}
