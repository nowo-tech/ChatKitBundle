<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Support;

use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Support\InvalidRetentionConfigurationException;
use Nowo\ChatKitBundle\Support\NullRetentionPolicyProvider;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\ScriptedRetentionProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class ChatRetentionTest extends TestCase
{
    public function testNullProviderProvidesNothing(): void
    {
        self::assertNull((new NullRetentionPolicyProvider())->retentionDays());
    }

    /**
     * @param int|null $asked Provider answer
     * @param int $configured Configured days
     * @param int $expected Days used
     * @param int $warnings Warnings logged
     */
    #[DataProvider('cases')]
    public function testResolution(?int $asked, int $configured, int $expected, int $warnings): void
    {
        $logger    = new RecordingLogger();
        $retention = new ChatRetention($configured, new ScriptedRetentionProvider([$asked]), $logger);

        self::assertSame($expected, $retention->days());
        self::assertCount($warnings, $logger->lines);
    }

    /**
     * 2.14 (REQ-RUNTIME-004 rule 9, G8): a provider answer of 0 or less stops the run (it used to fall back to the
     * configured value with a warning).
     */
    #[DataProvider('unusableAnswers')]
    public function testAnUnusableProviderAnswerFailsClosed(int $asked, int $configured): void
    {
        $logger    = new RecordingLogger();
        $retention = new ChatRetention($configured, new ScriptedRetentionProvider([$asked]), $logger);

        try {
            $retention->days();
            self::fail('An unusable provider answer must stop the run.');
        } catch (RetentionUnavailableException $exception) {
            self::assertSame('RetentionPolicyProviderInterface', $exception->setting);
        }
        self::assertSame([], $logger->lines);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function unusableAnswers(): iterable
    {
        yield 'zero' => [0, 200];
        yield 'negative' => [-5, 200];
        yield 'zero with a configured value below the minimum' => [0, 5];
    }

    /**
     * @return iterable<string, array{int|null, int, int, int}>
     */
    public static function cases(): iterable
    {
        yield 'provider wins' => [90, 365, 90, 0];
        yield 'null falls back' => [null, 365, 365, 0];
        yield 'below minimum is raised' => [10, 365, 30, 1];
        yield 'minimum is accepted' => [30, 365, 30, 0];
        yield 'valid provider ignores an invalid configured value' => [90, 0, 90, 0];
        yield 'configured below minimum' => [null, 5, 30, 1];
        yield 'maximum is accepted' => [ChatRetention::MAX_DAYS, 365, ChatRetention::MAX_DAYS, 0];
        yield 'above maximum is lowered' => [ChatRetention::MAX_DAYS + 1, 365, ChatRetention::MAX_DAYS, 1];
        yield 'ten to the thirteen is lowered' => [10 ** 13, 365, ChatRetention::MAX_DAYS, 1];
        yield 'PHP_INT_MAX is lowered' => [PHP_INT_MAX, 365, ChatRetention::MAX_DAYS, 1];
        yield 'configured above maximum is lowered' => [null, PHP_INT_MAX, ChatRetention::MAX_DAYS, 1];
    }

    public function testNoProviderUsesTheConfiguredDays(): void
    {
        self::assertSame(120, (new ChatRetention(120))->days());
        self::assertSame(30, (new ChatRetention(1))->days());
    }

    public function testTheMaximumWarningCarriesValuesOnly(): void
    {
        $logger = new RecordingLogger();
        (new ChatRetention(PHP_INT_MAX, null, $logger))->days();

        self::assertSame(['warning Chat retention above the maximum was lowered. ' . PHP_INT_MAX . ' 36500 configuration'], $logger->lines);
    }

    public function testWarningsCarryValuesOnly(): void
    {
        $logger = new RecordingLogger();
        (new ChatRetention(365, new ScriptedRetentionProvider([7]), $logger))->days();

        self::assertSame(['warning Chat retention below the minimum was raised. 7 30 provider'], $logger->lines);
    }

    public function testProviderIsAskedAgainOnEveryCall(): void
    {
        $provider  = new ScriptedRetentionProvider([60, 90, null]);
        $retention = new ChatRetention(365, $provider);

        self::assertSame(60, $retention->days());
        self::assertSame(90, $retention->days());
        self::assertSame(365, $retention->days());
        self::assertSame(3, $provider->calls);
    }

    public function testProviderFailurePropagates(): void
    {
        $provider = new class implements RetentionPolicyProviderInterface {
            public function retentionDays(): ?int
            {
                throw new RuntimeException('settings unavailable');
            }
        };

        $this->expectException(RuntimeException::class);
        (new ChatRetention(365, $provider))->days();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidConfigured(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
        yield 'int_min' => [PHP_INT_MIN];
    }

    /**
     * @param int $configured Invalid configured days
     */
    #[DataProvider('invalidConfigured')]
    public function testAnInvalidConfiguredValueIsRefused(int $configured): void
    {
        $this->expectException(InvalidRetentionConfigurationException::class);
        (new ChatRetention($configured))->days();
    }

    public function testAnInvalidConfiguredValueIsRefusedWhenTheProviderGivesNothingUsable(): void
    {
        $this->expectException(InvalidRetentionConfigurationException::class);
        (new ChatRetention(0, new ScriptedRetentionProvider([null])))->days();
    }
}
