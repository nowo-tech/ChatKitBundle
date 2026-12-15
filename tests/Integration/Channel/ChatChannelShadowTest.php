<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelResolver;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Symfony\Component\HttpFoundation\Request;

use function array_column;

/**
 * 2.19 (spec 010): with `key_prefix: project:` the host's `project:acme` answer falls under ChatKit's prefix and is
 * ignored (ChatKit owns the keys of its prefix).
 */
final class ChatChannelShadowTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        return self::channelsConfig('project:');
    }

    public function testAHostAnswerUnderTheOwnedPrefixIsIgnored(): void
    {
        $ana  = $this->user('Ana');
        $port = $this->get(ChatChannelPort::class);

        self::assertNotContains(TestChannelProvider::KEY, array_column($port->channelsFor($ana), 'key'));
        self::assertNull($port->contextChannel($ana, Request::create('/projects/acme/board')));
        self::assertNull($port->find(TestChannelProvider::KEY));
        self::assertInstanceOf(ChatChannelResolver::class, $port);
        self::assertNotInstanceOf(ChatChannelResolver::class, $port->inner());
    }
}
