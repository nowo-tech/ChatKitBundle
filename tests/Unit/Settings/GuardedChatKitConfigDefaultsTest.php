<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\GuardedChatKitConfigProvider;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * 2.15 (audit ZFV-M1): a host provider that leaves a number, limit or push option out gets the configured value
 * through the guard of the port, never the bundle default (a looser upload size, download TTL, save cap or a `full`
 * push payload).
 */
#[CoversClass(GuardedChatKitConfigProvider::class)]
#[CoversClass(ChatKitConfig::class)]
final class GuardedChatKitConfigDefaultsTest extends TestCase
{
    public function testWhatTheHostLeavesOutIsTheConfiguredValue(): void
    {
        $host  = new MutableChatKitConfigProvider();
        $guard = new GuardedChatKitConfigProvider($host, $this->configured());

        $host->config = new ChatKitConfig(pushIcon: '/icon.png');
        $config       = $guard->current();
        self::assertSame('ids', $config->pushPayload(), 'configured push_payload: ids');
        self::assertTrue($config->pushPreview());
        self::assertSame(5_242_880, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_BYTES));
        self::assertSame(60, $config->limit(ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS));
        self::assertSame(100, $config->limit(ChatKitSettings::SAVE_MAX_PER_USER));
        self::assertSame(3, $config->supportCloseAfterDays(), 'a 2.14 number too');
        self::assertSame(20, $config->limit(ChatKitSettings::MAX_PINS), 'not configured either: the default');
        self::assertSame('/icon.png', $config->pushIcon());

        // What the host gives wins (also through with(), and over copies).
        $host->config = (new ChatKitConfig(limits: [ChatKitSettings::ATTACHMENTS_MAX_BYTES => 1024], pushPayload: 'full'))->withRetentionUnavailable()->with(supportCloseAfterDays: 9);
        $config       = $guard->current();
        self::assertSame(1024, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_BYTES));
        self::assertSame('full', $config->pushPayload());
        self::assertSame(9, $config->supportCloseAfterDays());
        self::assertSame(60, $config->limit(ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS));
        self::assertTrue($config->retentionInvalid());

        // A host value that breaks a pair with the configured partner keeps the configured pair.
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 500]);
        $config       = $guard->current();
        self::assertSame([20, 100], [$config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)]);
    }

    /**
     * Audit ZFV-v-I1: a reset pair leaves the explicit settings by key, so a broken host pair with one side equal to
     * its default still comes out as the configured pair, never mixed.
     */
    public function testABrokenHostPairWithOneSideEqualToTheDefaultGetsTheConfiguredPair(): void
    {
        $host  = new MutableChatKitConfigProvider();
        $guard = new GuardedChatKitConfigProvider($host, $this->configured());
        $pair  = static fn (ChatKitConfig $config): array => [$config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)];

        // Timeout equals its default (60), lease 30 is not above it.
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 60, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 30]);
        self::assertSame([20, 100], $pair($guard->current()));

        // Lease equals its default (300), timeout 300 is not below it.
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 300, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 300]);
        self::assertSame([20, 100], $pair($guard->current()));
    }

    /**
     * Audit ZFV-v2-L1: with() does not mark a pair as given when the pair check rejected the overlay.
     */
    public function testARejectedWithOverlayGetsTheConfiguredPair(): void
    {
        $host  = new MutableChatKitConfigProvider();
        $guard = new GuardedChatKitConfigProvider($host, new ConfiguredChatKitConfigProvider(limits: [
            ChatKitSettings::SEARCH_MIN_QUERY_LENGTH          => 5,
            ChatKitSettings::SEARCH_MAX_QUERY_LENGTH          => 50,
            ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 20,
            ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS   => 100,
        ]));

        $host->config = (new ChatKitConfig())->with(limits: [ChatKitSettings::SEARCH_MIN_QUERY_LENGTH => 40, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH => 30]);
        $config       = $guard->current();
        self::assertSame([5, 50], [$config->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $config->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH)]);

        $host->config = (new ChatKitConfig())->with(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 60, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 30]);
        $config       = $guard->current();
        self::assertSame([20, 100], [$config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)]);

        $host->config = (new ChatKitConfig())->with(limits: [ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 30]);
        $config       = $guard->current();
        self::assertSame([20, 100], [$config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)]);

        // A valid overlay stays given.
        $host->config = (new ChatKitConfig())->with(limits: [ChatKitSettings::SEARCH_MIN_QUERY_LENGTH => 3, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH => 30]);
        $config       = $guard->current();
        self::assertSame([3, 30], [$config->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $config->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH)]);
    }

    public function testTheConfiguredProviderPassesThroughUnchanged(): void
    {
        $configured = $this->configured();
        $guard      = new GuardedChatKitConfigProvider($configured, $configured);

        self::assertSame($configured->current(), $guard->current());
        $full = new ChatKitConfig(100, 2, 3, 4, 5, 6, 7, limits: array_map(static fn (array $bounds): int => $bounds[2], ChatKitConfig::LIMITS), pushPreview: false, pushPayload: 'full');
        self::assertSame($full, $full->withConfiguredDefaults($configured->current()), 'nothing missing: the same object');
    }

    private function configured(): ConfiguredChatKitConfigProvider
    {
        return new ConfiguredChatKitConfigProvider(
            supportCloseAfterDays: 3,
            limits: [
                ChatKitSettings::ATTACHMENTS_MAX_BYTES                => 5_242_880,
                ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS => 60,
                ChatKitSettings::SAVE_MAX_PER_USER                    => 100,
                ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS     => 20,
                ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS       => 100,
            ],
            pushPreview: true,
            pushPayload: 'ids',
        );
    }
}
