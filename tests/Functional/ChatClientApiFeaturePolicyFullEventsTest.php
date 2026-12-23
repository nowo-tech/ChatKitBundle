<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.38 (spec 023): with `realtime_events: full` (no context policy), the person's hub topic carries the bodies of every
 * kind: while the client feature policy narrows the kinds, realtime is not offered (`me.features.realtime` false,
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

        // Every kind: realtime as usual.
        $policy->answer = new ChatClientFeatures(ChatClientFeatures::FEATURES);
        self::assertTrue($this->ok('GET', '/api/chat/v1/me', 'ana', null)['features']['realtime']);
        self::assertSame(200, $this->call('GET', '/api/chat/v1/realtime', 'ana', null)->getStatusCode());

        $policy->answer = new ChatClientFeatures(ChatClientFeatures::FEATURES, ['direct', 'channel']);
        self::assertFalse($this->ok('GET', '/api/chat/v1/me', 'ana', null)['features']['realtime']);
        self::assertError($this->call('GET', '/api/chat/v1/realtime', 'ana', null), 403, 'feature_unavailable', ['feature' => 'realtime']);
    }
}
