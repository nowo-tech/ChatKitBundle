<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

use function assert;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.18.1: `channels.create_on_list: false` keeps the 2.18.0 behaviour — a list writes nothing and asks no listener; the
 * channel shows once someone opens it.
 */
final class ChatChannelCreateOnListOffTest extends DatabaseTestCase
{
    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['channels' => ['create_on_list' => false]]]];
    }

    public function testAListWritesNothingAndAsksNoListener(): void
    {
        self::assertFalse($this->kernel->getContainer()->getParameter('nowo_chat_kit.channels.create_on_list'));
        $asked      = 0;
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatChannelOpeningEvent::class, static function () use (&$asked): void {
            ++$asked;
        });
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $ana = $this->user('Ana');

        $client->loginUser($ana);
        $client->request(Request::METHOD_GET, '/chat/api/conversations');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        /** @var array{conversations: list<mixed>} $list */
        $list = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $list['conversations']);
        self::assertSame([], $this->get(ChatQueryInterface::class)->conversationsFor($ana));
        self::assertSame(0, $asked);
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count(['channelKey' => TestChannelProvider::KEY]));
    }
}
