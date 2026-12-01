<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\InstanceSettingsChatKitConfigProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;

/**
 * 2.14 (REQ-RUNTIME-004 rules 2, 3 and 9): the `chat_kit` Instance Settings section over the bundle configuration.
 */
#[CoversClass(InstanceSettingsChatKitConfigProvider::class)]
#[CoversClass(ConfiguredChatKitConfigProvider::class)]
final class InstanceSettingsChatKitConfigProviderTest extends TestCase
{
    private InMemoryInstanceSettings $store;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store  = new InMemoryInstanceSettings();
        $this->logger = new RecordingLogger();
    }

    public function testAnEmptySectionKeepsTheConfiguration(): void
    {
        $configured = $this->configured();
        $config     = $this->provider()->current();

        self::assertEquals($configured->current(), $config);
        self::assertNull($config->retentionDays());
        self::assertSame([], $this->logger->lines);
    }

    public function testStoredValuesWinAndAChangeAppliesOnTheNextCall(): void
    {
        $provider            = $this->provider();
        $this->store->values = [
            'chat_kit.retention_days'                => 400,
            'chat_kit.support_close_after_days'      => 0,
            'chat_kit.support_resume_after_days'     => 2,
            'chat_kit.auto_reply_interval_hours'     => 12,
            'chat_kit.digest_delay_minutes'          => 5,
            'chat_kit.digest_interval_minutes'       => 240,
            'chat_kit.attachments_pending_ttl_hours' => 48,
            'chat_kit.push_url'                      => '/inbox/{uuid}',
            'chat_kit.push_icon'                     => 'https://cdn.example.com/icon.png',
            'chat_kit.channels_url'                  => '  ',
        ];
        $config = $provider->current();

        self::assertSame(400, $config->retentionDays());
        self::assertFalse($config->retentionInvalid());
        self::assertSame(0, $config->supportCloseAfterDays());
        self::assertSame(2, $config->supportResumeAfterDays());
        self::assertSame(12, $config->autoReplyIntervalHours());
        self::assertSame(5, $config->digestDelayMinutes());
        self::assertSame(240, $config->digestIntervalMinutes());
        self::assertSame(48, $config->attachmentsPendingTtlHours());
        self::assertSame('/inbox/{uuid}', $config->pushUrl());
        self::assertSame('https://cdn.example.com/icon.png', $config->pushIcon(), 'passed on: the guard decorating the port checks it');
        self::assertSame('/rooms', $config->channelsUrl(), 'blank: the configured link');

        // Saved from another request (worker mode): the next call sees it, nothing is memoized here.
        $this->store->values['chat_kit.support_resume_after_days'] = 9;
        self::assertSame(9, $provider->current()->supportResumeAfterDays());
        unset($this->store->values['chat_kit.support_resume_after_days']);
        self::assertSame(7, $provider->current()->supportResumeAfterDays());
    }

    public function testOutOfRangeNumbersAreIgnoredWithAWarningWithoutTheValue(): void
    {
        $this->store->values = [
            'chat_kit.support_close_after_days'      => -1,
            'chat_kit.support_resume_after_days'     => 0,
            'chat_kit.auto_reply_interval_hours'     => 9999999,
            'chat_kit.digest_delay_minutes'          => 0,
            'chat_kit.digest_interval_minutes'       => 99999999,
            'chat_kit.attachments_pending_ttl_hours' => 721,
        ];
        $config = $this->provider()->current();

        self::assertSame(30, $config->supportCloseAfterDays());
        self::assertSame(7, $config->supportResumeAfterDays());
        self::assertSame(4, $config->autoReplyIntervalHours());
        self::assertSame(15, $config->digestDelayMinutes());
        self::assertSame(60, $config->digestIntervalMinutes());
        self::assertSame(24, $config->attachmentsPendingTtlHours());
        self::assertCount(6, $this->logger->lines);
        $logged = (string) json_encode($this->logger->lines);
        self::assertStringContainsString('chat_kit.attachments_pending_ttl_hours', $logged);
        self::assertStringNotContainsString('9999999', $logged);
        self::assertStringNotContainsString('721', $logged);
    }

    public function testAnOutOfRangeRetentionIsKeptInvalidSoThePurgeFailsClosed(): void
    {
        $this->store->values = ['chat_kit.retention_days' => 7];
        $config              = $this->provider()->current();

        self::assertSame(7, $config->retentionDays());
        self::assertTrue($config->retentionInvalid());
    }

    public function testAStoreFailureKeepsTheConfigurationAndMakesTheRetentionUnavailable(): void
    {
        $this->store->failing = true;
        $config               = $this->provider()->current();

        self::assertSame(30, $config->supportCloseAfterDays());
        self::assertTrue($config->retentionInvalid(), 'never purge with a configured window the store may override');
        self::assertCount(1, $this->logger->lines);
        $logged = (string) json_encode($this->logger->lines);
        self::assertStringContainsString(RuntimeException::class, $logged);
        self::assertStringNotContainsString('secret-db-value', $logged);
    }

    public function testWithoutTheRetentionFieldTheStoreIsNotAskedForIt(): void
    {
        $this->store->values = ['chat_kit.retention_days' => 7];
        $provider            = new InstanceSettingsChatKitConfigProvider($this->store, $this->configured(), $this->logger, false);

        self::assertNull($provider->current()->retentionDays(), 'runtime.retention_days answers the retention');
        $this->store->failing = true;
        self::assertFalse($provider->current()->retentionInvalid());
    }

    public function testTheConfiguredProviderBuildsItsSettingsOnce(): void
    {
        $configured = $this->configured();

        self::assertSame($configured->current(), $configured->current());
        $default = (new ConfiguredChatKitConfigProvider())->current();
        $bare    = new ChatKitConfig();
        self::assertSame($bare->limits(), $default->limits());
        self::assertSame($bare->notificationOptions(), $default->notificationOptions());
        self::assertSame([$bare->supportCloseAfterDays(), $bare->supportResumeAfterDays(), $bare->autoReplyIntervalHours(), $bare->digestDelayMinutes(), $bare->digestIntervalMinutes(), $bare->attachmentsPendingTtlHours()], [$default->supportCloseAfterDays(), $default->supportResumeAfterDays(), $default->autoReplyIntervalHours(), $default->digestDelayMinutes(), $default->digestIntervalMinutes(), $default->attachmentsPendingTtlHours()]);
    }

    private function provider(): InstanceSettingsChatKitConfigProvider
    {
        return new InstanceSettingsChatKitConfigProvider($this->store, $this->configured(), $this->logger);
    }

    private function configured(): ConfiguredChatKitConfigProvider
    {
        return new ConfiguredChatKitConfigProvider(channelsUrl: '/rooms');
    }
}
