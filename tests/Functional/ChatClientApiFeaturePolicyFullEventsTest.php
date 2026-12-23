<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_diff;
use function array_values;

/**
 * 2.38 (spec 023): with `realtime_events: full` (no context policy), the person's hub topic carries the bodies of every
 * kind: while the client feature policy is restricted (narrowed kinds or any feature denied), realtime is not offered (`me.features.realtime` false,
 * `GET realtime` 403 `feature_unavailable`).
 */
final class ChatClientApiFeaturePolicyFullEventsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'      => ['context_policy' => null, 'feature_policy' => TestClientFeaturePolicy::class],
            'realtime_events' => 'full',
        ]);
    }

    public function testNarrowedKindsTurnRealtimeOff(): void
    {
        $this->tokens()->grant('ana', $this->user('Ana'), [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');
        $policy = $this->get(TestClientFeaturePolicy::class);

        // Everything allowed: realtime as usual.
        $policy->answer = ChatClientFeatures::all();
        self::assertTrue($this->ok('GET', '/api/chat/v1/me', 'ana', null)['features']['realtime']);
        self::assertSame(200, $this->call('GET', '/api/chat/v1/realtime', 'ana', null)->getStatusCode());

        $policy->answer = new ChatClientFeatures(ChatClientFeatures::FEATURES, ['direct', 'channel']);
        self::assertFalse($this->ok('GET', '/api/chat/v1/me', 'ana', null)['features']['realtime']);
        self::assertError($this->call('GET', '/api/chat/v1/realtime', 'ana', null), 403, 'feature_unavailable', ['feature' => 'realtime']);
    }

    public function testADeniedFeatureTurnsRealtimeOffWithEveryKind(): void
    {
        // An agent's topic carries every ticket: a policy that denies `supportInbox` (all kinds allowed) is restricted too.
        $this->tokens()->grant('bea', $this->user('Agent Bea'), [ChatClientPrincipal::SCOPE_READ], null, 'tok-bea');
        $this->get(TestClientFeaturePolicy::class)->answer = new ChatClientFeatures(array_values(array_diff(ChatClientFeatures::FEATURES, ['supportInbox', 'supportInboxWrite'])));
        $me                                                = $this->ok('GET', '/api/chat/v1/me', 'bea', null);
        self::assertFalse($me['features']['supportInbox']);
        self::assertFalse($me['features']['realtime']);
        self::assertError($this->call('GET', '/api/chat/v1/realtime', 'bea', null), 403, 'feature_unavailable', ['feature' => 'realtime']);
    }
}
