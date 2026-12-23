<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\ClientApi;

use Nowo\ChatKitBundle\ClientApi\AllowAllChatClientFeaturePolicy;
use Nowo\ChatKitBundle\ClientApi\ChatClientFeatureGate;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

use function str_contains;

/**
 * 2.38 (spec 023): the client feature policy is asked once per request, person and context, never kept across
 * requests (reset), and a policy that throws answers null (logged).
 */
final class ChatClientFeatureGateTest extends TestCase
{
    public function testTheAnswerIsKeptForTheRequestOnly(): void
    {
        $policy    = new TestClientFeaturePolicy();
        $logger    = new RecordingLogger();
        $gate      = new ChatClientFeatureGate($policy, $logger);
        $principal = new ChatClientPrincipal(new TestUser('Ana'), [ChatClientPrincipal::SCOPE_READ], 'tok');
        $request   = new Request();

        $policy->answer = ChatClientFeatures::supportOnly();
        self::assertSame($policy->answer, $gate->resolve($request, $principal, 'personal'));
        self::assertSame($policy->answer, $gate->resolve($request, $principal, 'personal'));
        self::assertCount(1, $policy->asked, 'once per request, person and context');
        $gate->resolve($request, $principal, null);
        self::assertCount(2, $policy->asked, 'another context is asked');
        $gate->resolve(new Request(), $principal, 'personal');
        self::assertCount(3, $policy->asked, 'another request is asked');
        $gate->reset();
        $gate->resolve($request, $principal, 'personal');
        self::assertCount(4, $policy->asked, 'kernel.reset forgets every answer');

        $failing       = new TestClientFeaturePolicy();
        $failing->fail = true;
        $gate          = new ChatClientFeatureGate($failing, $logger);
        self::assertNull($gate->resolve($request, $principal, 'personal'));
        self::assertNull($gate->resolve($request, $principal, 'personal'));
        self::assertCount(1, $failing->asked, 'the failure is kept for the request too');
        self::assertCount(1, $logger->lines);
        self::assertTrue(str_contains($logger->lines[0], 'error Chat client feature policy'));
        self::assertFalse(str_contains($logger->lines[0], 'tok'), 'never the token id');
    }

    public function testWithoutAPolicyEverything(): void
    {
        $principal = new ChatClientPrincipal(new TestUser('Ana'), [ChatClientPrincipal::SCOPE_READ], 'tok');
        self::assertFalse((new ChatClientFeatureGate())->resolve(new Request(), $principal, null)?->restricted());
        self::assertFalse((new AllowAllChatClientFeaturePolicy())->featuresFor($principal, 'personal')->restricted());
    }

    public function testTheFeatureOfARoute(): void
    {
        self::assertSame(ChatClientFeatureGate::BASE, ChatClientFeatureGate::featureOf('nowo_chat_api_v1_me'));
        self::assertSame('send', ChatClientFeatureGate::featureOf('nowo_chat_api_v1_send'));
        self::assertSame('supportWrite', ChatClientFeatureGate::featureOf('nowo_chat_api_v1_support_open'));
        self::assertNull(ChatClientFeatureGate::featureOf('nowo_chat_api_v1_unknown'));
        self::assertNull(ChatClientFeatureGate::featureOf('nowo_chat_web_me'));
        self::assertNull(ChatClientFeatureGate::featureOf(null));
    }
}
