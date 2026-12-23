<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;

use function array_column;
use function array_intersect_key;
use function array_replace_recursive;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (spec 010): ChatKit-owned channels in the client API v1 — features, context mapping (contextOf), Idempotency-Key,
 * the same codes as the web UI and the audited 404 for anything outside the token's context.
 */
final class ChatClientApiChannelsTest extends ChannelTestCase
{
    use ClientApiCalls;

    private const string CREATE = '/api/chat/v1/channels';

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]), self::channelsConfig());
    }

    public function testCreateManageAndListInTheMappedContext(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->user('Bea');
        $this->contexts()->acmeMembers[$ana->getChatPublicId()] = true;
        $this->tokens()->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $this->tokens()->grant('ana-r', $ana);

        $me = $this->ok('GET', '/api/chat/v1/me', 'ana-rw', 'org:acme');
        self::assertTrue($me['features']['channelManagement']);
        self::assertTrue($me['features']['channelCreate']);
        self::assertFalse($this->ok('GET', '/api/chat/v1/me', 'ana-rw', 'personal')['features']['channelCreate'], 'no scope maps to the personal context');
        self::assertSame(['org:acme'], array_column($this->ok('GET', '/api/chat/v1/channels/scopes', 'ana-rw', 'org:acme')['scopes'], 'key'));
        self::assertSame([], $this->ok('GET', '/api/chat/v1/channels/scopes', 'ana-rw', 'personal')['scopes']);

        $body = json_encode(['name' => 'Ops', 'members' => ['people' => [['uuid' => $luis->getChatPublicId()]]]], JSON_THROW_ON_ERROR);
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', $body), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'personal', $body, ['Idempotency-Key' => 'k-1']), 403, 'create_forbidden');
        $created = $this->call('POST', self::CREATE, 'ana-rw', 'org:acme', $body, ['Idempotency-Key' => 'k-1']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $channel = self::decode($created)['channel'];
        $again   = $this->call('POST', self::CREATE, 'ana-rw', 'org:acme', $body, ['Idempotency-Key' => 'k-1']);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame($channel['uuid'], self::decode($again)['channel']['uuid']);
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', json_encode(['name' => 'ops'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'k-2']), 409, 'name_taken', ['similarTo' => 'Ops', 'archived' => false]);

        $base = '/api/chat/v1/channels/' . $channel['uuid'];
        self::assertSame('admin', $this->ok('GET', $base, 'ana-rw', 'org:acme')['channel']['myRole']);
        self::assertError($this->call('GET', $base, 'ana-rw', 'personal'), 404, 'not_found');
        self::assertError($this->call('POST', $base . '/archive', 'ana-r', 'org:acme'), 403, 'insufficient_scope');
        $rules = $this->ok('GET', $base . '/members', 'ana-rw', 'org:acme')['rules'];
        self::assertCount(2, $rules);
        self::assertSame('Luis', $rules[1]['user']['name']);
        $response = $this->call('PATCH', $base, 'ana-rw', 'org:acme', json_encode(['description' => 'On call'], JSON_THROW_ON_ERROR));
        self::assertSame('On call', self::decode($response)['channel']['description']);

        // The list: the channel row carries the block in its context, and nothing outside it.
        $list = $this->ok('GET', '/api/chat/v1/conversations', 'ana-rw', 'org:acme')['conversations'];
        $rows = array_column($list, 'channel', 'uuid');
        self::assertSame(['uuid' => $channel['uuid'], 'visibility' => 'public', 'archived' => false, 'myRole' => 'admin'], $rows[$channel['conversationUuid']]);
        self::assertNotContains($channel['conversationUuid'], array_column($this->ok('GET', '/api/chat/v1/conversations', 'ana-rw', 'personal')['conversations'], 'uuid'));

        self::assertSame(['Bea'], array_column($this->ok('GET', '/api/chat/v1/channels/people?channel=' . $channel['uuid'], 'ana-rw', 'org:acme')['people'], 'name'));
        self::assertError($this->call('GET', '/api/chat/v1/channels/people?scope=' . TestChannelPolicy::SCOPE, 'ana-rw', 'personal'), 404, 'not_found');
        self::assertSame(['Any role', 'Developers'], array_column($this->ok('GET', '/api/chat/v1/channels/groups?scope=org:acme&parentType=project&parentId=atlas', 'ana-rw', 'org:acme')['groups'], 'label'));
        $added = $this->call('POST', $base . '/members', 'ana-rw', 'org:acme', json_encode(['members' => ['groups' => [['type' => 'user_group', 'id' => 'design']]]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'm-1']);
        self::assertSame(200, $added->getStatusCode(), (string) $added->getContent());
        $groupRule = self::decode($added)['added'][0]['ruleId'];
        self::assertSame('admin', $this->ok('POST', $base . '/members/' . $rules[1]['ruleId'] . '/role', 'ana-rw', 'org:acme', json_encode(['role' => 'admin'], JSON_THROW_ON_ERROR))['rule']['role']);
        self::assertTrue($this->ok('DELETE', $base . '/members/' . $groupRule, 'ana-rw', 'org:acme')['ok']);
        self::assertTrue($this->ok('POST', $base . '/archive', 'ana-rw', 'org:acme')['channel']['archived']);
        self::assertFalse($this->ok('DELETE', $base . '/archive', 'ana-rw', 'org:acme')['channel']['archived']);
        self::assertTrue($this->ok('POST', $base . '/leave', 'ana-rw', 'org:acme')['ok']);
        // A public channel stays visible in its scope after leaving (no role, no rights).
        self::assertNull($this->ok('GET', $base, 'ana-rw', 'org:acme')['channel']['myRole']);
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', '{"name":', ['Idempotency-Key' => 'k-3']), 422, 'invalid_body');
    }

    /**
     * Beacon condition 3: every channel route checks access on each request; a channel the caller cannot see (private,
     * archived private, out of context, unknown) is the same 404, never 403, so channel uuids cannot be probed.
     */
    public function testEveryRouteAnswers404ForAChannelTheCallerCannotSee(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        foreach ([$ana, $bea] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
        }
        $this->tokens()->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $this->tokens()->grant('bea-rw', $bea, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $private  = self::decode($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', json_encode(['name' => 'Board', 'visibility' => 'private'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'p-1']))['channel'];
        $archived = self::decode($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', json_encode(['name' => 'Old board', 'visibility' => 'private'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'p-2']))['channel'];
        $this->ok('POST', self::CREATE . '/' . $archived['uuid'] . '/archive', 'ana-rw', 'org:acme');
        $rule = $this->ok('GET', self::CREATE . '/' . $private['uuid'] . '/members', 'ana-rw', 'org:acme')['rules'][0]['ruleId'];
        self::assertSame($private['conversationUuid'], $this->ok('GET', self::CREATE . '/' . $private['uuid'], 'ana-rw', 'org:acme')['channel']['conversationUuid']);

        $members = json_encode(['people' => [['uuid' => $bea->getChatPublicId()]]], JSON_THROW_ON_ERROR);
        foreach ([[$private['uuid'], 'bea-rw', 'org:acme'], [$archived['uuid'], 'bea-rw', 'org:acme'], [$private['uuid'], 'ana-rw', 'personal'], ['0190a1b2-0000-7000-8000-000000000000', 'ana-rw', 'org:acme']] as [$uuid, $token, $context]) {
            $base = self::CREATE . '/' . $uuid;
            foreach ([['GET', $base, null, []], ['PATCH', $base, '{"name":"Mine"}', []], ['POST', $base . '/archive', null, []], ['DELETE', $base . '/archive', null, []], ['POST', $base . '/leave', null, []], ['GET', $base . '/members', null, []], ['POST', $base . '/members', $members, ['Idempotency-Key' => 'm-1']], ['DELETE', $base . '/members/' . $rule, null, []], ['POST', $base . '/members/' . $rule . '/role', '{"role":"member"}', []], ['GET', self::CREATE . '/people?channel=' . $uuid, null, []], ['GET', self::CREATE . '/groups?channel=' . $uuid, null, []]] as [$method, $url, $body, $headers]) {
                self::assertError($this->call($method, $url, $token, $context, $body, $headers), 404, 'not_found');
            }
        }
    }

    public function testCreateScopesKeysBodiesAndUnknownRules(): void
    {
        $ana                                                    = $this->user('Ana');
        $this->contexts()->acmeMembers[$ana->getChatPublicId()] = true;
        $this->tokens()->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);

        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', json_encode(['name' => 'Ops', 'scope' => 'org:other'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'c-1']), 403, 'create_forbidden');
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', '{}', ['Idempotency-Key' => str_repeat('k', 300)]), 400, 'idempotency_key_invalid');
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', '"text"', ['Idempotency-Key' => 'c-2']), 422, 'invalid_body');
        self::assertError($this->call('POST', self::CREATE, 'ana-rw', 'org:acme', '{', ['Idempotency-Key' => 'c-3']), 422, 'invalid_body');
        $created = $this->call('POST', self::CREATE, 'ana-rw', 'org:acme', json_encode(['name' => 'Ops'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'c-4']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $uuid = self::decode($created)['channel']['uuid'];
        self::assertError($this->call('DELETE', self::CREATE . '/' . $uuid . '/members/0190a1b2-0000-7000-8000-000000000000', 'ana-rw', 'org:acme'), 404, 'not_found');
    }

    public function testScopeRequiredNamesOnlyTheContextsScopes(): void
    {
        $ana = $this->user('Ana');
        $vic = $this->user('Viewer Vic');
        foreach ([$ana, $vic] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
            $this->tokens()->grant($user->getChatDisplayName(), $user, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        }
        // Audit ZKF-L2: org:beta maps to the org:acme context too; org:gamma belongs to no context of the token.
        $this->policy()->extraScopes = ['Ana' => ['org:beta', 'org:gamma'], 'Viewer Vic' => ['org:beta', 'org:gamma']];
        $this->policy()->contexts    = ['org:beta' => 'org:acme'];
        $body                        = json_encode(['name' => 'Ops'], JSON_THROW_ON_ERROR);

        $refused = $this->call('POST', self::CREATE, 'Ana', 'org:acme', $body, ['Idempotency-Key' => 's-1']);
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame(['error' => 'scope_required', 'scopes' => ['org:acme', 'org:beta']], array_intersect_key(self::decode($refused), ['error' => true, 'scopes' => true]));
        // Nobody may create in any scope of the context: 403, and no scope is named.
        self::assertError($this->call('POST', self::CREATE, 'Viewer Vic', 'org:acme', $body, ['Idempotency-Key' => 's-2']), 403, 'create_forbidden');
    }

    public function testACreateReplayIsA404OnceTheCreatorCannotSeeTheChannel(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        foreach ([$ana, $bea] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
            $this->tokens()->grant($user->getChatDisplayName(), $user, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        }
        $body    = json_encode(['name' => 'Board', 'visibility' => 'private', 'members' => ['people' => [['uuid' => $bea->getChatPublicId(), 'role' => 'admin']]]], JSON_THROW_ON_ERROR);
        $channel = self::decode($this->call('POST', self::CREATE, 'Ana', 'org:acme', $body, ['Idempotency-Key' => 'r-1']))['channel'];
        $anaRule = $this->ok('GET', self::CREATE . '/' . $channel['uuid'] . '/members', 'Bea', 'org:acme')['rules'][0]['ruleId'];
        self::assertSame(200, $this->call('DELETE', self::CREATE . '/' . $channel['uuid'] . '/members/' . $anaRule, 'Bea', 'org:acme')->getStatusCode());

        // Audit ZKF-L1: the replay does not show the channel Ana can no longer see.
        self::assertError($this->call('POST', self::CREATE, 'Ana', 'org:acme', $body, ['Idempotency-Key' => 'r-1']), 404, 'not_found');
    }
}
