<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

use const PHP_INT_MAX;

/**
 * 2.14 (REQ-RUNTIME-004 rule 9, G10): the value object validates every value a provider gives; the defaults are the
 * 2.13 configuration defaults.
 */
#[CoversClass(ChatKitConfig::class)]
final class ChatKitConfigTest extends TestCase
{
    public function testDefaultsAreThe213ConfigurationDefaults(): void
    {
        $config = new ChatKitConfig();

        self::assertNull($config->retentionDays());
        self::assertFalse($config->retentionInvalid());
        self::assertSame(30, $config->supportCloseAfterDays());
        self::assertSame(7, $config->supportResumeAfterDays());
        self::assertSame(4, $config->autoReplyIntervalHours());
        self::assertSame(15, $config->digestDelayMinutes());
        self::assertSame(60, $config->digestIntervalMinutes());
        self::assertSame(24, $config->attachmentsPendingTtlHours());
        self::assertSame('/?chat={uuid}', $config->pushUrl());
        self::assertNull($config->pushIcon());
        self::assertNull($config->channelsUrl());
    }

    public function testNumbersAreClampedToTheirRange(): void
    {
        $low = new ChatKitConfig(null, -1, 0, 0, 0, -5, 0);
        self::assertSame(0, $low->supportCloseAfterDays());
        self::assertSame(1, $low->supportResumeAfterDays());
        self::assertSame(1, $low->autoReplyIntervalHours());
        self::assertSame(1, $low->digestDelayMinutes());
        self::assertSame(1, $low->digestIntervalMinutes());
        self::assertSame(1, $low->attachmentsPendingTtlHours());

        $high = new ChatKitConfig(null, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX);
        self::assertSame(ChatKitConfig::MAX_DAYS, $high->supportCloseAfterDays());
        self::assertSame(ChatKitConfig::MAX_DAYS, $high->supportResumeAfterDays());
        self::assertSame(ChatKitConfig::MAX_AUTO_REPLY_INTERVAL_HOURS, $high->autoReplyIntervalHours());
        self::assertSame(ChatKitConfig::MAX_DIGEST_MINUTES, $high->digestDelayMinutes());
        self::assertSame(ChatKitConfig::MAX_DIGEST_MINUTES, $high->digestIntervalMinutes());
        self::assertSame(ChatKitConfig::MAX_ATTACHMENTS_PENDING_TTL_HOURS, $high->attachmentsPendingTtlHours());
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function retentions(): iterable
    {
        yield 'minimum' => [30, false];
        yield 'maximum' => [36500, false];
        yield 'below the minimum' => [29, true];
        yield 'zero' => [0, true];
        yield 'negative' => [-1, true];
        yield 'above the maximum' => [36501, true];
    }

    #[DataProvider('retentions')]
    public function testTheRetentionIsNeverClampedButMarkedInvalid(int $days, bool $invalid): void
    {
        $config = new ChatKitConfig($days);

        self::assertSame($days, $config->retentionDays());
        self::assertSame($invalid, $config->retentionInvalid());
    }

    public function testAnUnavailableRetentionStaysUnavailableThroughEveryCopy(): void
    {
        $config = (new ChatKitConfig(90))->withRetentionUnavailable();
        self::assertTrue($config->retentionInvalid());
        self::assertTrue($config->with(supportResumeAfterDays: 3)->retentionInvalid());
        self::assertTrue($config->withLinks('/x', null, null)->retentionInvalid());
        self::assertFalse((new ChatKitConfig(90))->with(supportResumeAfterDays: 3)->retentionInvalid());
    }

    public function testWithOverlaysOnlyTheGivenValues(): void
    {
        $base = new ChatKitConfig(120, 10, 2, 3, 5, 6, 7, '/a/{uuid}', '/icon.png', '/rooms');
        $copy = $base->with(supportCloseAfterDays: 0, pushIcon: '/other.png');

        self::assertSame(120, $copy->retentionDays());
        self::assertSame(0, $copy->supportCloseAfterDays());
        self::assertSame(2, $copy->supportResumeAfterDays());
        self::assertSame(3, $copy->autoReplyIntervalHours());
        self::assertSame(5, $copy->digestDelayMinutes());
        self::assertSame(6, $copy->digestIntervalMinutes());
        self::assertSame(7, $copy->attachmentsPendingTtlHours());
        self::assertSame('/a/{uuid}', $copy->pushUrl());
        self::assertSame('/other.png', $copy->pushIcon());
        self::assertSame('/rooms', $copy->channelsUrl());
        self::assertSame('/icon.png', $base->pushIcon());

        $cleared = $base->withLinks('/b/{uuid}', null, null);
        self::assertSame('/b/{uuid}', $cleared->pushUrl());
        self::assertNull($cleared->pushIcon());
        self::assertNull($cleared->channelsUrl());
        self::assertSame(120, $cleared->retentionDays());
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function links(): iterable
    {
        yield 'path' => ['/?chat={uuid}', '/?chat={uuid}'];
        yield 'https' => ['https://app.example.com/c/{uuid}', 'https://app.example.com/c/{uuid}'];
        yield 'custom app scheme (configured, trusted)' => ['beacon://chat/{uuid}', 'beacon://chat/{uuid}'];
        yield 'relative without slash (configured, trusted)' => ['chat?c={uuid}', 'chat?c={uuid}'];
        yield 'null' => [null, null];
        yield 'blank' => ['   ', null];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'javascript upper case with spaces' => ['  JavaScript:alert(1)', null];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', null];
        yield 'vbscript' => ['vbscript:msgbox', null];
        yield 'blob' => ['blob:https://example.com/x', null];
        yield 'file' => ['file:///etc/passwd', null];
        yield 'control character' => ["/chat\n{uuid}", null];
        yield 'tab inside the scheme' => ["java\tscript:alert(1)", null];
        yield 'too long' => ['/' . str_repeat('a', ChatKitConfig::URL_MAX_LENGTH), null];
    }

    #[DataProvider('links')]
    public function testSafeLinkRefusesScriptOrControlCharacters(?string $url, ?string $expected): void
    {
        self::assertSame($expected, ChatKitConfig::safeLink($url));
    }

    /**
     * Audits ZFO-L1 and ZFO-L2: the settings keep every link as given (null `push_url`: the bundle default), so the
     * guard decorating the port sees an unsafe stored link (and refuses it with a warning) and a configured link is
     * used byte for byte, as in 2.13.
     */
    #[DataProvider('links')]
    public function testLinksAreKeptAsGivenUntilTheGuardDecides(?string $url): void
    {
        $config = new ChatKitConfig(pushUrl: $url, pushIcon: $url, channelsUrl: $url);
        self::assertSame($url ?? ChatKitConfig::DEFAULT_PUSH_URL, $config->pushUrl());
        self::assertSame($url, $config->pushIcon());
        self::assertSame($url, $config->channelsUrl());
        self::assertSame($url ?? ChatKitConfig::DEFAULT_PUSH_URL, $config->with(supportCloseAfterDays: 3)->pushUrl());
    }
}
