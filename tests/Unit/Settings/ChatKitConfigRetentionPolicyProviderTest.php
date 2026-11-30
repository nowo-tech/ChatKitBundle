<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitConfigRetentionPolicyProvider;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * 2.14 (G3, REQ-RUNTIME-004 rule 9): the default retention port answers from the settings port and fails closed.
 */
#[CoversClass(ChatKitConfigRetentionPolicyProvider::class)]
final class ChatKitConfigRetentionPolicyProviderTest extends TestCase
{
    public function testTheConfiguredProviderKeepsTheConfiguredRetention(): void
    {
        $provider = new ChatKitConfigRetentionPolicyProvider(new ConfiguredChatKitConfigProvider());

        self::assertNull($provider->retentionDays());
        self::assertSame(365, (new ChatRetention(365, $provider))->days(), 'the 2.13 behaviour');
    }

    public function testAValidOverrideIsTheRetentionAndAChangeAppliesOnTheNextRun(): void
    {
        $settings = new MutableChatKitConfigProvider();
        $provider = new ChatKitConfigRetentionPolicyProvider($settings);

        $settings->config = new ChatKitConfig(90);
        self::assertSame(90, (new ChatRetention(365, $provider))->days());
        $settings->config = new ChatKitConfig(400);
        self::assertSame(400, (new ChatRetention(365, $provider))->days());
    }

    public function testAnInvalidOverrideFailsClosed(): void
    {
        $settings         = new MutableChatKitConfigProvider();
        $settings->config = new ChatKitConfig(10);

        $this->expectException(RetentionUnavailableException::class);
        $this->expectExceptionMessage('chat_kit.retention_days');

        (new ChatKitConfigRetentionPolicyProvider($settings))->retentionDays();
    }

    public function testAFailingProviderFailsClosed(): void
    {
        $settings          = new MutableChatKitConfigProvider();
        $settings->failing = true;

        try {
            (new ChatKitConfigRetentionPolicyProvider($settings))->retentionDays();
            self::fail('A failing settings provider must stop the purge.');
        } catch (RetentionUnavailableException $exception) {
            self::assertSame(ChatKitConfigRetentionPolicyProvider::SETTING, $exception->setting);
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            self::assertStringNotContainsString('store down', $exception->getMessage());
        }
    }
}
