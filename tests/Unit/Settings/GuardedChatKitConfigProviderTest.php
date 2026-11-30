<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\GuardedChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function json_encode;

/**
 * 2.14 (REQ-RUNTIME-004 rule 8, G5): whatever provider answers, a link that is not the configured one must pass the
 * env-only {@see LinkUrlPolicy}; a refused one gives way to the configured link, logged without the value.
 */
#[CoversClass(GuardedChatKitConfigProvider::class)]
final class GuardedChatKitConfigProviderTest extends TestCase
{
    private MutableChatKitConfigProvider $inner;

    private RecordingLogger $logger;

    private GuardedChatKitConfigProvider $guarded;

    protected function setUp(): void
    {
        $this->inner   = new MutableChatKitConfigProvider();
        $this->logger  = new RecordingLogger();
        $configured    = new ConfiguredChatKitConfigProvider(pushUrl: 'beacon://chat/{uuid}', pushIcon: 'http://intranet.local/icon.png', channelsUrl: '/rooms');
        $this->guarded = new GuardedChatKitConfigProvider($this->inner, $configured, new LinkUrlPolicy(['cdn.example.com']), $this->logger);
    }

    public function testTheConfiguredLinksStayTrusted(): void
    {
        $this->inner->config = new ChatKitConfig(90, pushUrl: 'beacon://chat/{uuid}', pushIcon: 'http://intranet.local/icon.png', channelsUrl: '/rooms');
        $config              = $this->guarded->current();

        self::assertSame($this->inner->config, $config, 'nothing to change: the same object');
        self::assertSame([], $this->logger->lines);
    }

    public function testTheConfiguredProviderItselfIsPassedThrough(): void
    {
        $configured = new ConfiguredChatKitConfigProvider(pushUrl: 'beacon://chat/{uuid}');
        $guarded    = new GuardedChatKitConfigProvider($configured, $configured);

        self::assertSame($configured->current(), $guarded->current());
    }

    public function testRefusedLinksFallBackToTheConfiguredOnes(): void
    {
        $this->inner->config = new ChatKitConfig(90, 5, pushUrl: 'https://evil.example/{uuid}', pushIcon: 'https://10.0.0.1/x.png', channelsUrl: '//evil.example/rooms');
        $config              = $this->guarded->current();

        self::assertSame('beacon://chat/{uuid}', $config->pushUrl());
        self::assertSame('http://intranet.local/icon.png', $config->pushIcon());
        self::assertSame('/rooms', $config->channelsUrl());
        self::assertSame(90, $config->retentionDays(), 'the other values are kept');
        self::assertSame(5, $config->supportCloseAfterDays());
        self::assertCount(3, $this->logger->lines);
        $logged = (string) json_encode($this->logger->lines);
        self::assertStringContainsString('chat_kit.push_url', $logged);
        self::assertStringContainsString('chat_kit.push_icon', $logged);
        self::assertStringContainsString('chat_kit.channels_url', $logged);
        self::assertStringNotContainsString('evil.example', $logged);
        self::assertStringNotContainsString('10.0.0.1', $logged);
    }

    public function testAcceptedLinksAreUsed(): void
    {
        $this->inner->config = new ChatKitConfig(pushUrl: '/inbox/{uuid}', pushIcon: 'https://cdn.example.com/icon.png', channelsUrl: null);
        $config              = $this->guarded->current();

        self::assertSame('/inbox/{uuid}', $config->pushUrl());
        self::assertSame('https://cdn.example.com/icon.png', $config->pushIcon());
        self::assertNull($config->channelsUrl(), 'no link is always safe');
        self::assertSame([], $this->logger->lines);
    }

    public function testAScriptLinkNeverReachesTheGuard(): void
    {
        $this->inner->config = new ChatKitConfig(pushUrl: 'javascript:alert(1)');

        self::assertSame('/?chat={uuid}', $this->guarded->current()->pushUrl(), 'dropped by ChatKitConfig: the bundle default, a same-site path');
    }

    public function testAnUnavailableRetentionSurvivesTheGuard(): void
    {
        $this->inner->config = (new ChatKitConfig(pushUrl: 'https://evil.example/{uuid}'))->withRetentionUnavailable();

        self::assertTrue($this->guarded->current()->retentionInvalid());
    }
}
