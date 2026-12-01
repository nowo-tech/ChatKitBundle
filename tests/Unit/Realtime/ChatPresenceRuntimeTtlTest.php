<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Realtime;

use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * 2.15 (REQ-RUNTIME-004): `presence_ttl` is asked from the settings port on every heartbeat; without a port the
 * constructor value applies (the 2.14 behaviour).
 */
#[CoversClass(ChatPresence::class)]
final class ChatPresenceRuntimeTtlTest extends TestCase
{
    public function testEveryHeartbeatUsesTheTtlOfThatMoment(): void
    {
        $ttls = [];
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item->method('expiresAfter')->willReturnCallback(static function (mixed $ttl) use (&$ttls, $item): CacheItemInterface {
            $ttls[] = $ttl;

            return $item;
        });
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->method('save')->willReturn(true);
        $settings = $this->createStub(ChatUserSettingsRepository::class);
        $host     = new MutableChatKitConfigProvider();
        $user     = new TestUser('Ana');

        $presence     = new ChatPresence($pool, $settings, 90, runtimeSettings: $host);
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::PRESENCE_TTL => 45]);
        $presence->heartbeat($user, true);
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::PRESENCE_TTL => 5]);
        $presence->heartbeat($user, false);
        (new ChatPresence($pool, $settings, 90))->heartbeat($user, true);

        self::assertSame([45, 30, 90], $ttls, 'per heartbeat; a value below the minimum is clamped to 30');
    }
}
