<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\InstanceSettingsChatKitConfigProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function json_encode;

/**
 * 2.15 (REQ-RUNTIME-004 rules 2, 3 and 9): the limits, sizes, TTLs and push options from the `chat_kit` Instance
 * Settings section — stored values win, out-of-range ones (or above the stored cap) are ignored with a warning that
 * never quotes the value, broken pairs are ignored as a pair, a store failure keeps the configuration, and a saved
 * value applies to the next call (worker mode).
 */
#[CoversClass(InstanceSettingsChatKitConfigProvider::class)]
final class InstanceSettingsChatKitLimitsTest extends TestCase
{
    private InMemoryInstanceSettings $store;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store  = new InMemoryInstanceSettings();
        $this->logger = new RecordingLogger();
    }

    public function testAnEmptySectionKeepsTheConfiguredLimits(): void
    {
        $config = $this->provider()->current();

        self::assertSame(40, $config->limit(ChatKitSettings::MAX_PINS));
        self::assertSame(ChatKitConfig::LIMITS[ChatKitSettings::SEARCH_PAGE_SIZE][2], $config->limit(ChatKitSettings::SEARCH_PAGE_SIZE));
        self::assertTrue($config->pushPreview());
        self::assertSame('full', $config->pushPayload());
        self::assertSame([], $this->logger->lines);
    }

    public function testStoredValuesWinAndAChangeAppliesOnTheNextCall(): void
    {
        $provider = $this->provider();
        /** @var array<string, int|string> $stored */
        $stored = [];
        foreach (ChatKitConfig::LIMITS as $setting => [$min]) {
            $stored['chat_kit.' . $setting] = $min + 1;
        }
        // A pair that fits: the lease above the timeout, the minimum length below the maximum.
        $stored['chat_kit.attachments_scan_lease_seconds'] = 500;
        $stored['chat_kit.search_max_query_length']        = 100;
        $stored['chat_kit.push_preview']                   = 'off';
        $stored['chat_kit.push_payload']                   = 'ids';
        $this->store->values                               = $stored;
        $config                                            = $provider->current();

        foreach (ChatKitConfig::LIMITS as $setting => $bounds) {
            self::assertSame($stored['chat_kit.' . $setting], $config->limit($setting), $setting);
        }
        self::assertFalse($config->pushPreview());
        self::assertSame('ids', $config->pushPayload());
        self::assertSame([], $this->logger->lines);

        // Saved from another request (worker mode): the next call sees it; removed, the configured value is back.
        $this->store->values['chat_kit.max_pins'] = 77;
        self::assertSame(77, $provider->current()->limit(ChatKitSettings::MAX_PINS));
        unset($this->store->values['chat_kit.max_pins'], $this->store->values['chat_kit.push_preview']);
        self::assertSame(40, $provider->current()->limit(ChatKitSettings::MAX_PINS));
        self::assertTrue($provider->current()->pushPreview());
    }

    public function testOutOfRangeAndAboveTheStoredCapAreIgnoredWithAWarningWithoutTheValue(): void
    {
        $this->store->values = [
            'chat_kit.attachments_max_bytes'          => 104_857_601,
            'chat_kit.attachments_max_per_message'    => 0,
            'chat_kit.presence_ttl'                   => 86_401,
            'chat_kit.max_pins'                       => 1001,
            'chat_kit.message_menu_save_max_per_user' => 100_001,
            'chat_kit.search_page_size'               => 51,
            'chat_kit.push_preview'                   => 'yes',
            'chat_kit.push_payload'                   => 'everything',
        ];
        $config = $this->provider()->current();

        self::assertSame(26_214_400, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_BYTES));
        self::assertSame(10, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_PER_MESSAGE));
        self::assertSame(90, $config->limit(ChatKitSettings::PRESENCE_TTL));
        self::assertSame(40, $config->limit(ChatKitSettings::MAX_PINS));
        self::assertSame(500, $config->limit(ChatKitSettings::SAVE_MAX_PER_USER));
        self::assertSame(20, $config->limit(ChatKitSettings::SEARCH_PAGE_SIZE));
        self::assertTrue($config->pushPreview());
        self::assertSame('full', $config->pushPayload());
        self::assertCount(8, $this->logger->lines);
        $logged = (string) json_encode($this->logger->lines);
        self::assertStringContainsString('chat_kit.presence_ttl', $logged);
        self::assertStringContainsString('chat_kit.push_payload', $logged);
        self::assertStringNotContainsString('104857601', $logged);
        self::assertStringNotContainsString('everything', $logged);
    }

    public function testAStoredZeroNeverLiftsTheSaveCap(): void
    {
        $this->store->values = ['chat_kit.message_menu_save_max_per_user' => 0, 'chat_kit.auto_away_minutes' => 0];
        $config              = $this->provider()->current();

        self::assertSame(500, $config->limit(ChatKitSettings::SAVE_MAX_PER_USER), '0 = unlimited is configuration-only (audit ZFV-L1)');
        self::assertSame(0, $config->limit(ChatKitSettings::AUTO_AWAY_MINUTES), '0 = never away lifts no cap: storable');
        self::assertCount(1, $this->logger->lines);
    }

    public function testAStoredPairThatBreaksItsRuleIsIgnoredAsAPair(): void
    {
        $this->store->values = ['chat_kit.attachments_scan_timeout_seconds' => 400, 'chat_kit.search_min_query_length' => 45, 'chat_kit.search_max_query_length' => 40];
        $config              = $this->provider()->current();

        self::assertSame(60, $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), 'not below the configured lease (300)');
        self::assertSame(300, $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS));
        self::assertSame(2, $config->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH));
        self::assertSame(200, $config->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH));
        self::assertCount(2, $this->logger->lines);

        // A stored value that fits the configured partner is used.
        $this->store->values = ['chat_kit.attachments_scan_timeout_seconds' => 299, 'chat_kit.search_min_query_length' => 10, 'chat_kit.search_max_query_length' => 10];
        $fits                = $this->provider()->current();
        self::assertSame(299, $fits->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS));
        self::assertSame([10, 10], [$fits->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $fits->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH)], 'min may equal max');
    }

    public function testAStoreFailureKeepsTheConfiguredLimits(): void
    {
        $this->store->failing = true;
        $config               = $this->provider()->current();

        self::assertSame(40, $config->limit(ChatKitSettings::MAX_PINS));
        self::assertTrue($config->pushPreview());
        self::assertCount(1, $this->logger->lines);
    }

    private function provider(): InstanceSettingsChatKitConfigProvider
    {
        return new InstanceSettingsChatKitConfigProvider($this->store, new ConfiguredChatKitConfigProvider(limits: [ChatKitSettings::MAX_PINS => 40], pushPreview: true), $this->logger);
    }
}
