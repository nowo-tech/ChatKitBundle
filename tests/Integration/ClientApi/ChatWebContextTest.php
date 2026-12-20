<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\ClientApi;

use Nowo\ChatKitBundle\ClientApi\ChatClientCall;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Worker\ChatRequestBoundaryListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use UnexpectedValueException;

use function array_replace_recursive;

/**
 * 2.24: ChatWebContext asks the host once per person and main request (kept on the request: FrankenPHP worker mode),
 * forgets the answer on reset and at request boundaries, refuses a malformed key, and filters nothing without its
 * request, resolver or policy.
 */
final class ChatWebContextTest extends ChannelTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::channelsConfig(), self::clientApiConfig(['client_api' => ['web_context_resolver' => TestWebContextResolver::class]]));
    }

    public function testWithoutAMainRequestThereIsNoContext(): void
    {
        $this->resolver()->key = 'personal';

        self::assertNull($this->context()->keyFor($this->user('Ana')));
        self::assertSame(0, $this->resolver()->calls);
    }

    public function testTheAnswerIsKeptPerPersonOnTheMainRequestUntilReset(): void
    {
        $ana                   = $this->user('Ana');
        $bea                   = $this->user('Bea');
        $this->resolver()->key = 'personal';
        $requests              = $this->get(RequestStack::class);
        $requests->push(new Request());

        self::assertSame('personal', $this->context()->keyFor($ana));
        $this->resolver()->key = 'org:acme';
        self::assertSame('personal', $this->context()->keyFor($ana), 'kept for the request');
        self::assertSame('org:acme', $this->context()->keyFor($bea), 'never shared between people');
        self::assertSame(2, $this->resolver()->calls);

        $this->context()->reset();
        self::assertSame('org:acme', $this->context()->keyFor($ana));
        $this->get(ChatRequestBoundaryListener::class)->clear();
        $this->resolver()->key = null;
        self::assertNull($this->context()->keyFor($ana));
        self::assertNull($this->context()->keyFor($ana));
        self::assertSame(4, $this->resolver()->calls, 'a null answer is kept too');

        // A new main request (worker mode) starts without an answer.
        $requests->pop();
        $requests->push(new Request());
        $this->resolver()->key = 'personal';
        self::assertSame('personal', $this->context()->keyFor($ana));
        self::assertSame(5, $this->resolver()->calls);
    }

    public function testASubRequestSharesTheAnswerOfItsMainRequest(): void
    {
        $ana                   = $this->user('Ana');
        $this->resolver()->key = 'personal';
        $requests              = $this->get(RequestStack::class);
        $requests->push(new Request());
        self::assertSame('personal', $this->context()->keyFor($ana));

        $requests->push(Request::create('/_fragment'));
        $this->resolver()->key = 'org:acme';
        self::assertSame('personal', $this->context()->keyFor($ana), 'the main request answers');
        self::assertSame(1, $this->resolver()->calls);
    }

    public function testAClientApiRequestHasNoWebContext(): void
    {
        $this->resolver()->key = 'personal';
        $request               = new Request();
        $request->attributes->set(ChatClientCall::ATTRIBUTE, true);
        $this->get(RequestStack::class)->push($request);

        self::assertNull($this->context()->keyFor($this->user('Ana')));
        self::assertSame(0, $this->resolver()->calls, 'the client API has its own context header');
    }

    public function testAMalformedKeyIsRefused(): void
    {
        $this->get(RequestStack::class)->push(new Request());
        $this->resolver()->key = 'org acme';

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('ChatWebContextResolverInterface::contextFor() must answer null or a key');
        $this->context()->keyFor($this->user('Ana'));
    }

    public function testWithoutAResolverOrAPolicyNothingIsFiltered(): void
    {
        $ana          = $this->user('Ana');
        $conversation = $this->get(ChatService::class)->openDirect($ana, $this->user('Bea'));
        $requests     = $this->get(RequestStack::class);
        $requests->push(new Request());
        $bare = new ChatWebContext($this->get(ChatAccess::class), $requests, $this->resolver());

        self::assertNull($bare->keyFor($ana), 'no policy: no context');
        self::assertSame([[$conversation], []], $bare->split($ana, 'personal', [$conversation]));
        // 2.27: no policy, nothing is placed elsewhere.
        self::assertSame([], $bare->elsewhere($ana, 'personal', [$conversation]));
        self::assertNull($bare->outsideContext($ana, 'personal', $conversation));
        self::assertSame([], $this->context()->elsewhere($ana, 'personal', []), 'nothing hidden: the policy is not asked');
        self::assertSame(0, $this->resolver()->calls);
        self::assertNull((new ChatWebContext($this->get(ChatAccess::class), $requests))->keyFor($ana));
        // reset() without a request stack is a no-op.
        (new ChatWebContext($this->get(ChatAccess::class)))->reset();
    }

    private function context(): ChatWebContext
    {
        return $this->get(ChatWebContext::class);
    }

    private function resolver(): TestWebContextResolver
    {
        return $this->get(TestWebContextResolver::class);
    }
}
