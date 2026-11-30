<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\GuardedChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\InstanceSettingsChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function str_repeat;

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeLinks(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:image/png;base64,AAAA'];
        yield 'control character' => ["/inbox\n{uuid}"];
        yield 'too long' => ['/' . str_repeat('a', ChatKitConfig::URL_MAX_LENGTH)];
    }

    /**
     * Audit ZFO-L1: an unsafe stored link reaches the guard as stored (not swapped for the bundle default first), is
     * refused with a warning, and the configured link applies, also for the optional icon and channels links.
     */
    #[DataProvider('unsafeLinks')]
    public function testAnUnsafeLinkIsRefusedWithAWarningAndTheConfiguredLinkApplies(string $unsafe): void
    {
        $this->inner->config = new ChatKitConfig(pushUrl: $unsafe, pushIcon: $unsafe, channelsUrl: $unsafe);
        $config              = $this->guarded->current();

        self::assertSame('beacon://chat/{uuid}', $config->pushUrl(), 'the configured link, not the bundle default');
        self::assertSame('http://intranet.local/icon.png', $config->pushIcon());
        self::assertSame('/rooms', $config->channelsUrl());
        self::assertCount(3, $this->logger->lines);
        $logged = (string) json_encode($this->logger->lines);
        self::assertStringContainsString('chat_kit.push_url', $logged);
        self::assertStringContainsString('chat_kit.push_icon', $logged);
        self::assertStringContainsString('chat_kit.channels_url', $logged);
        self::assertStringNotContainsString('alert', $logged);
        self::assertStringNotContainsString('base64', $logged);
        self::assertStringNotContainsString('inbox', $logged);
    }

    /**
     * Audit ZFO-L2: a configured `data:` icon and a configured link over 2048 characters stay as configured (2.13),
     * through the configured provider, the guard and an Instance Settings section that leaves them empty.
     */
    public function testConfiguredDataIconAndLongLinkStayByteForByte(): void
    {
        $icon       = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        $long       = '/chat/{uuid}?' . str_repeat('x', ChatKitConfig::URL_MAX_LENGTH);
        $configured = new ConfiguredChatKitConfigProvider(pushUrl: $long, pushIcon: $icon);
        $logger     = new RecordingLogger();
        $direct     = new GuardedChatKitConfigProvider($configured, $configured, new LinkUrlPolicy(), $logger);
        $overStore  = new GuardedChatKitConfigProvider(new InstanceSettingsChatKitConfigProvider(new InMemoryInstanceSettings(), $configured), $configured, new LinkUrlPolicy(), $logger);

        self::assertSame([$long, $icon], $configured->current()->notificationLinks());
        self::assertSame([$long, $icon], $direct->current()->notificationLinks());
        self::assertSame([$long, $icon], $overStore->current()->notificationLinks());
        self::assertSame([], $logger->lines, 'a configured link is trusted: no warning');
    }

    public function testAnUnavailableRetentionSurvivesTheGuard(): void
    {
        $this->inner->config = (new ChatKitConfig(pushUrl: 'https://evil.example/{uuid}'))->withRetentionUnavailable();

        self::assertTrue($this->guarded->current()->retentionInvalid());
    }
}
