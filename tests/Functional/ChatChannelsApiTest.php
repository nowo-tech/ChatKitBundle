<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_keys;
use function assert;
use function json_decode;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (spec 010): the dock's channel routes — CSRF, 404 parity for unknown / invisible / out-of-scope channels, the
 * full lifecycle and the pickers.
 */
final class ChatChannelsApiTest extends ChannelTestCase
{
    private KernelBrowser $client;

    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testLifecycleThroughTheDockRoutes(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->user('Bea');
        $this->login($ana);

        self::assertSame(['scopes' => [['key' => 'org:acme', 'default' => false, 'canCreate' => true, 'canCreatePublic' => true]]], $this->call('GET', '/chat/api/channels/scopes'));
        self::assertSame(['Luis', 'Bea'], array_column($this->call('GET', '/chat/api/channels/people?scope=org:acme')['people'], 'name'));
        self::assertSame(['user_group', 'project'], array_column($this->call('GET', '/chat/api/channels/groups?scope=org:acme')['groups'], 'type'));
        self::assertSame(['Any role', 'Developers'], array_column($this->call('GET', '/chat/api/channels/groups?scope=org:acme&parentType=project&parentId=atlas')['groups'], 'label'));
        $this->call('GET', '/chat/api/channels/people?scope=org:other', expect: 404);

        $created = $this->call('POST', '/chat/api/channels', ['name' => 'Design', 'visibility' => 'private', 'members' => ['people' => [['uuid' => $luis->getChatPublicId()]], 'groups' => []]], 201, ['HTTP_IDEMPOTENCY_KEY' => 'create-1']);
        $channel = $created['channel'];
        self::assertSame('Design', $channel['name']);
        self::assertSame('admin', $channel['myRole']);
        self::assertSame(['manage' => true, 'archive' => true, 'leave' => true, 'addMembers' => true, 'makePublic' => true, 'delete' => true], $channel['permissions']);
        self::assertSame(2, $channel['membersCount']);
        self::assertTrue($this->call('POST', '/chat/api/channels', ['name' => 'Design', 'visibility' => 'private', 'members' => ['people' => [['uuid' => $luis->getChatPublicId()]], 'groups' => []]], 200, ['HTTP_IDEMPOTENCY_KEY' => 'create-1'])['replayed']);
        self::assertSame('name_taken', $this->call('POST', '/chat/api/channels', ['name' => 'design'], 409)['error']);
        // The people picker of the channel leaves out who is in it already.
        self::assertSame(['Bea'], array_column($this->call('GET', '/chat/api/channels/people?channel=' . $channel['uuid'])['people'], 'name'));

        $base = '/chat/api/channels/' . $channel['uuid'];
        // 2.46: without a ChatChannelSettingsLinksInterface the settings answer is unchanged (no `links` key).
        self::assertSame(['channel'], array_keys($this->call('GET', $base)));
        $updated = $this->call('PATCH', $base, ['name' => 'Design team', 'description' => 'Weekly', 'version' => $channel['version']])['channel'];
        self::assertSame('Design team', $updated['name']);
        self::assertSame('channel_conflict', $this->call('PATCH', $base, ['name' => 'x y', 'version' => $channel['version']], 409)['error']);
        $members = $this->call('GET', $base . '/members')['rules'];
        self::assertSame(['Ana', 'Luis'], array_column(array_column($members, 'user'), 'name'));
        $added = $this->call('POST', $base . '/members', ['members' => ['people' => [], 'groups' => [['type' => 'user_group', 'id' => 'design']]]]);
        self::assertSame('group', $added['added'][0]['kind']);
        self::assertSame('Group design', $added['added'][0]['group']['label']);
        self::assertSame('admin', $this->call('POST', $base . '/members/' . $members[1]['ruleId'] . '/role', ['role' => 'admin'])['rule']['role']);
        $this->call('DELETE', $base . '/members/' . $added['added'][0]['ruleId']);
        self::assertTrue($this->call('POST', $base . '/archive')['channel']['archived']);
        self::assertSame('archived', $this->call('POST', $base . '/members', ['members' => ['people' => [['uuid' => $this->user('Bea')->getChatPublicId()]]]], 409)['error']);
        self::assertFalse($this->call('DELETE', $base . '/archive')['channel']['archived']);
        $this->call('POST', $base . '/leave');

        // Ana left: the channel is now invisible to her (404, as for an unknown one).
        $this->call('GET', $base, expect: 404);
        $this->call('GET', '/chat/api/channels/0190a1b2-0000-7000-8000-000000000000', expect: 404);
    }

    public function testCsrfValidationAndParity(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $eve  = $this->user('Stranger Eve');
        $this->login($ana);
        $channel = $this->call('POST', '/chat/api/channels', ['name' => 'Ops', 'members' => ['people' => [['uuid' => $luis->getChatPublicId(), 'role' => 'member']]]], 201)['channel'];
        $base    = '/chat/api/channels/' . $channel['uuid'];

        $this->client->request('POST', $base . '/archive', server: ['HTTP_X_CSRF_TOKEN' => 'forged']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('invalid_body', $this->raw('POST', '/chat/api/channels', 'not json', 422)['error']);
        self::assertSame('invalid_body', $this->raw('POST', '/chat/api/channels', '"text"', 422)['error']);
        self::assertSame('invalid_name', $this->call('POST', '/chat/api/channels', ['name' => 3], 422)['error']);
        self::assertSame('invalid_visibility', $this->call('POST', '/chat/api/channels', ['name' => 'a b', 'visibility' => 'secret'], 422)['error']);
        self::assertSame('invalid_members', $this->call('POST', '/chat/api/channels', ['name' => 'a b', 'members' => ['people' => 'x']], 422)['error']);
        self::assertSame('invalid_group', $this->call('POST', '/chat/api/channels', ['name' => 'a b', 'members' => ['groups' => [['type' => 'Bad Type', 'id' => 'x']]]], 422)['error']);
        self::assertSame('invalid_role', $this->call('POST', '/chat/api/channels', ['name' => 'a b', 'members' => ['people' => [['uuid' => 'x', 'role' => 'owner']]]], 422)['error']);
        self::assertSame('idempotency_key_invalid', $this->call('POST', '/chat/api/channels', ['name' => 'a b'], 400, ['HTTP_IDEMPOTENCY_KEY' => str_repeat('k', 200)])['error']);

        // A member: 403 on manage; a stranger: 404 everywhere.
        $this->login($luis);
        self::assertSame('manage_forbidden', $this->call('PATCH', $base, ['name' => 'Mine'], 403)['error']);
        self::assertSame('member', $this->call('GET', $base)['channel']['myRole']);
        $this->call('GET', '/chat/api/channels/groups?channel=' . $channel['uuid'], expect: 403);
        $this->login($eve);
        foreach ([['GET', $base], ['PATCH', $base], ['POST', $base . '/archive'], ['POST', $base . '/leave'], ['GET', $base . '/members']] as [$method, $url]) {
            self::assertSame('not_found', $this->call($method, $url, $method === 'GET' ? null : [], 404)['error'], $method . ' ' . $url);
        }

        // Beacon condition 3: a private channel is the same 404 for someone of its scope who is not a member, archived
        // or not, on every route.
        $this->login($ana);
        $private = $this->call('POST', '/chat/api/channels', ['name' => 'Board', 'visibility' => 'private'], 201)['channel'];
        $old     = $this->call('POST', '/chat/api/channels', ['name' => 'Old board', 'visibility' => 'private'], 201)['channel'];
        $this->call('POST', '/chat/api/channels/' . $old['uuid'] . '/archive');
        $rule = $this->call('GET', '/chat/api/channels/' . $private['uuid'] . '/members')['rules'][0]['ruleId'];
        // Beacon condition 1: the conversation links to its channel and the channel to its conversation.
        self::assertSame(['uuid' => $private['uuid'], 'visibility' => 'private', 'archived' => false, 'myRole' => 'admin'], $this->call('GET', '/chat/api/conversations/' . $private['conversationUuid'])['conversation']['channel']);
        $direct = $this->call('POST', '/chat/api/direct', ['userUuid' => $luis->getChatPublicId()])['conversation'];
        self::assertArrayHasKey('channel', $direct);
        self::assertNull($direct['channel']);
        $this->login($luis);
        foreach ([$private['uuid'], $old['uuid']] as $uuid) {
            $base = '/chat/api/channels/' . $uuid;
            foreach ([['GET', $base], ['PATCH', $base], ['POST', $base . '/archive'], ['DELETE', $base . '/archive'], ['POST', $base . '/leave'], ['GET', $base . '/members'], ['POST', $base . '/members'], ['DELETE', $base . '/members/' . $rule], ['POST', $base . '/members/' . $rule . '/role'], ['GET', '/chat/api/channels/people?channel=' . $uuid], ['GET', '/chat/api/channels/groups?channel=' . $uuid]] as [$method, $url]) {
                self::assertSame('not_found', $this->call($method, $url, $method === 'GET' ? null : [], 404)['error'], $method . ' ' . $url);
            }
        }
    }

    /**
     * 2.21 (Explore / join): the dock lists the channels it may join and joins one (CSRF; a private channel the caller
     * is not in is the same 404 as an unknown one).
     */
    public function testExploreAndJoinThroughTheDockRoutes(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->login($ana);
        $ops     = $this->call('POST', '/chat/api/channels', ['name' => 'Ops', 'description' => 'On call'], 201)['channel'];
        $private = $this->call('POST', '/chat/api/channels', ['name' => 'Board', 'visibility' => 'private'], 201)['channel'];

        $this->login($bea);
        $page = $this->call('GET', '/chat/api/channels?q=ON%20CALL');
        self::assertSame(['Ops'], array_column($page['channels'], 'name'));
        self::assertTrue($page['channels'][0]['canJoin']);
        self::assertSame('invalid_cursor', $this->call('GET', '/chat/api/channels?cursor=x', expect: 400)['error']);
        [$csrf, $this->csrf] = [$this->csrf, 'nope'];
        self::assertSame('invalid_csrf', $this->call('POST', '/chat/api/channels/' . $ops['uuid'] . '/join', [], 403)['error']);
        $this->csrf = $csrf;
        $joined     = $this->call('POST', '/chat/api/channels/' . $ops['uuid'] . '/join', [], 200, ['HTTP_IDEMPOTENCY_KEY' => 'join-1']);
        self::assertSame(['member', $ops['conversationUuid']], [$joined['channel']['myRole'], $joined['channel']['conversationUuid']]);
        self::assertSame('member', $this->call('POST', '/chat/api/channels/' . rawurlencode($ops['key']) . '/join', [])['channel']['myRole']);
        self::assertSame('idempotency_key_invalid', $this->call('POST', '/chat/api/channels/' . $ops['uuid'] . '/join', [], 400, ['HTTP_IDEMPOTENCY_KEY' => str_repeat('k', 300)])['error']);
        foreach ([$private['uuid'], '0190a1b2-0000-7000-8000-000000000000'] as $uuid) {
            self::assertSame('not_found', $this->call('POST', '/chat/api/channels/' . $uuid . '/join', [], 404)['error']);
        }
        self::assertTrue($this->call('GET', '/chat/api/channels')['channels'][0]['joined']);
    }

    private function login(TestUser $user): void
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string, channels: array{canCreate: bool, endpoints: array<string, string>}} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
        // The dock gets the Create channel right and the named routes.
        self::assertTrue($config['channels']['canCreate']);
        self::assertSame('/chat/api/channels', $config['channels']['endpoints']['create']);
        self::assertSame('/chat/api/channels', $config['channels']['endpoints']['explore']);
        self::assertSame('/chat/api/channels/__uuid__/join', $config['channels']['endpoints']['join']);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $url, ?array $body = null, int $expect = 200, array $server = []): array
    {
        return $this->raw($method, $url, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), $expect, $server);
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function raw(string $method, string $url, ?string $content, int $expect, array $server = []): array
    {
        $this->client->request($method, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'CONTENT_TYPE' => 'application/json'] + $server, content: $content);
        $response = $this->client->getResponse();
        self::assertSame($expect, $response->getStatusCode(), $method . ' ' . $url . ': ' . $response->getContent());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
