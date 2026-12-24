<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Http;

use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Http\ChatApiExceptionListener;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ChatApiExceptionListenerTest extends TestCase
{
    public function testRendersOnlyChatApiExceptions(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $other  = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new RuntimeException('x'));
        (new ChatApiExceptionListener())($other);
        self::assertNull($other->getResponse());

        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new ChatApiException('read_only', 403));
        (new ChatApiExceptionListener())($event);
        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertSame('{"ok":false,"error":"read_only"}', $event->getResponse()->getContent());

        $denied = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new ChatApiException('channel_denied', 403, null, 'Plan limit'));
        (new ChatApiExceptionListener())($denied);
        self::assertSame('{"ok":false,"error":"channel_denied","message":"Plan limit"}', $denied->getResponse()?->getContent());

        $broken = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new ChatApiException('channel_denied', 403, null, "Plan \xC3 limit"));
        (new ChatApiExceptionListener())($broken);
        self::assertSame(403, $broken->getResponse()?->getStatusCode(), 'host text that is not valid UTF-8 still answers');
        self::assertSame('{"ok":false,"error":"channel_denied","message":"Plan ? limit"}', $broken->getResponse()->getContent());
    }

    public function testAConversationGoneDuringAWebApiWriteIsNotFound(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $api    = new Request(attributes: ['_route' => 'nowo_chat_api_buzz']);
        $gone   = new ExceptionEvent($kernel, $api, HttpKernelInterface::MAIN_REQUEST, new ChatNotFoundException('conversation', 'c-1'));
        (new ChatApiExceptionListener())($gone);
        self::assertSame(404, $gone->getResponse()?->getStatusCode());
        self::assertSame('{"ok":false,"error":"not_found"}', $gone->getResponse()->getContent());

        $page = new ExceptionEvent($kernel, new Request(attributes: ['_route' => 'nowo_chat_page']), HttpKernelInterface::MAIN_REQUEST, new ChatNotFoundException('conversation', 'c-1'));
        (new ChatApiExceptionListener())($page);
        self::assertNull($page->getResponse(), 'pages keep their own handling');
    }
}
