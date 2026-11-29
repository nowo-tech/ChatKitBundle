<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\ClientApi;

use Nowo\ChatKitBundle\ClientApi\ChatClientRequestId;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Http\ChatApiExceptionListener;
use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function json_decode;

/**
 * 2.12 (spec 008): the client API's request id is the host's correlation id when the host registers a provider; ChatKit's
 * own id (a valid client header, else random) without one, or when the provider has no id or fails.
 */
final class ChatClientRequestIdCorrelationTest extends TestCase
{
    public function testTheHostsCorrelationIdWinsOverTheClientHeader(): void
    {
        $ids     = new ChatClientRequestId(self::provider('host-corr-1'));
        $request = self::apiRequest('client-chosen-id');

        self::assertSame('host-corr-1', $ids->idOf($request));
        // Asked once per request: the answer is kept in the request attributes.
        self::assertSame('host-corr-1', ChatClientRequestId::of($request));
        self::assertSame('host-corr-1', $ids->idOf($request));
    }

    public function testAProviderWithoutAnIdOrThatFailsFallsBackToChatKitsOwnId(): void
    {
        self::assertSame('client-chosen-id', (new ChatClientRequestId(self::provider(null)))->idOf(self::apiRequest('client-chosen-id')));
        self::assertSame('client-chosen-id', (new ChatClientRequestId(self::failing()))->idOf(self::apiRequest('client-chosen-id')));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (new ChatClientRequestId())->idOf(self::apiRequest(null)));
    }

    public function testTheResponseHeaderAndTheErrorBodyCarryTheSameHostId(): void
    {
        $ids      = new ChatClientRequestId(self::provider('host-corr-2'));
        $kernel   = $this->createStub(HttpKernelInterface::class);
        $request  = self::apiRequest('client-chosen-id');
        $listener = new ChatApiExceptionListener(null, $ids);
        $event    = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new ChatApiException('not_found', 404));
        $listener($event);
        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        $ids->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame('host-corr-2', $response->headers->get(ChatClientRequestId::HEADER));
        self::assertSame('host-corr-2', json_decode((string) $response->getContent(), true)['request_id'] ?? null);
    }

    public function testOtherRoutesGetNoHeader(): void
    {
        $ids      = new ChatClientRequestId(self::provider('host-corr-3'));
        $request  = new Request();
        $request->attributes->set('_route', 'nowo_chat_api_messages');
        $response = new Response();
        $ids->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertNull($response->headers->get(ChatClientRequestId::HEADER));
    }

    private static function apiRequest(?string $header): Request
    {
        $request = new Request();
        $request->attributes->set('_route', 'nowo_chat_api_v1_me');
        if ($header !== null) {
            $request->headers->set(ChatClientRequestId::HEADER, $header);
        }

        return $request;
    }

    private static function provider(?string $id): CorrelationIdProviderInterface
    {
        return new class($id) implements CorrelationIdProviderInterface {
            public function __construct(private readonly ?string $id)
            {
            }

            public function current(): ?CorrelationId
            {
                return $this->id === null ? null : new CorrelationId($this->id);
            }

            public function currentOrGenerate(): CorrelationId
            {
                return $this->current() ?? new CorrelationId('generated');
            }
        };
    }

    private static function failing(): CorrelationIdProviderInterface
    {
        return new class implements CorrelationIdProviderInterface {
            public function current(): ?CorrelationId
            {
                throw new RuntimeException('down');
            }

            public function currentOrGenerate(): CorrelationId
            {
                throw new RuntimeException('down');
            }
        };
    }
}
