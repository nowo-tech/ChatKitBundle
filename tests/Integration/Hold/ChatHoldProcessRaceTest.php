<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;
use function explode;
use function fclose;
use function implode;
use function is_resource;
use function microtime;
use function proc_close;
use function proc_open;
use function stream_get_contents;

use const PHP_BINARY;

/**
 * 2.51 (spec 028, contract point 14): two processes on a server database (MySQL / MariaDB REPEATABLE READ take their
 * snapshot at the first plain read). Use a throwaway database (the setup drops everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatHoldProcessRaceTest
 */
final class ChatHoldProcessRaceTest extends TestCase
{
    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testTwoPurgesAtOnceNeverDeleteAKeptRow(): void
    {
        $this->call(['setup', '300']);
        $this->call(['place', 'ana@example.test']);
        $start  = (string) (microtime(true) + 1.5);
        $first  = $this->start(['purge', $start, '300']);
        $second = $this->start(['purge', $start]);

        self::assertStringStartsWith('0 ', $this->finish($first));
        self::assertStringStartsWith('0 ', $this->finish($second));
        self::assertSame('300', $this->call(['count', 'ana@example.test']));
        self::assertSame('0', $this->call(['count', 'luis@example.test']));
    }

    /**
     * Without the hold service two runs at once both refuse. With `--without-holds` they share the work, and an ordinary
     * run beside one either refuses or finds nothing left.
     */
    public function testTwoRunsWithoutAServiceRefuseOrShareTheWork(): void
    {
        $this->call(['setup', '300']);
        $this->call(['place', 'ana@example.test']);
        self::assertStringStartsWith('0 ', $this->call(['purge', '0']));

        $start = (string) (microtime(true) + 1.5);
        foreach ([$this->start(['unheld', $start]), $this->start(['unheld', $start])] as $refused) {
            self::assertStringStartsWith('1 ', $this->finish($refused));
        }
        self::assertSame('300', $this->call(['count', 'ana@example.test']));

        $start    = (string) (microtime(true) + 1.5);
        $ending   = [$this->start(['unheld', $start, '--without-holds']), $this->start(['unheld', $start, '--without-holds'])];
        $ordinary = $this->start(['unheld', $start]);
        foreach ($ending as $process) {
            self::assertStringStartsWith('0 ', $this->finish($process));
        }
        self::assertMatchesRegularExpression('/^[01] /', $this->finish($ordinary));
        self::assertSame('0', $this->call(['count', 'ana@example.test']));
        self::assertStringStartsWith('0 ', $this->call(['unheld', '0']));
    }

    /**
     * The delete came first: a tombstone with its kept text, hidden by the purge. The purge came first: the delete finds
     * the message hidden and is refused, and the text is whole.
     */
    public function testAPurgeRacingADeleteLosesNoKeptText(): void
    {
        $this->call(['setup', '20']);
        $this->call(['place', 'ana@example.test']);
        $start  = microtime(true) + 1.5;
        $purge  = $this->start(['purge', (string) $start, '500']);
        $delete = $this->start(['delete', 'ana@example.test', (string) ($start + 0.2)]);

        self::assertStringStartsWith('0 ', $this->finish($purge));
        $answer = $this->finish($delete);
        foreach (['', 'after the next run'] as $when) {
            if ($answer === ChatNotFoundException::class) {
                self::assertSame('20', $this->call(['count', 'ana@example.test']), $when);
            } else {
                self::assertSame('of Ana', $this->call(['kept', $answer]), $answer . $when);
                self::assertSame('19', $this->call(['count', 'ana@example.test']), $when);
            }
            self::assertStringStartsWith('0 ', $this->call(['purge', '0']));
        }
    }

    /**
     * A hold committed while the first unit runs is honoured from the next unit on.
     */
    public function testAHoldPlacedDuringAUnitKeepsWhatTheNextOnesWouldDelete(): void
    {
        $this->call(['setup', '300']);
        $start = microtime(true) + 1.5;
        $purge = $this->start(['purge', (string) $start, '1500']);
        $place = $this->start(['place', 'ana@example.test', (string) ($start + 0.5)]);

        self::assertSame('placed', $this->finish($place));
        self::assertStringStartsWith('0 ', $this->finish($purge));
        // 600 messages, one of each person in turn, 500 to a unit: the last 50 of Ana's are in the second one.
        self::assertGreaterThanOrEqual(50, (int) $this->call(['count', 'ana@example.test']));
        self::assertSame('0', $this->call(['count', 'luis@example.test']));
    }

    /**
     * An erasure takes everything of the person, whether it came before, during or after a delete or an edit of theirs
     * that keeps texts for a hold.
     */
    #[DataProvider('writes')]
    public function testAnErasureRacingAWriteLeavesNoText(string $write, int $pause, float $eraseAfter, float $writeAfter): void
    {
        $this->call(['setup', '5']);
        $this->call(['place', 'ana@example.test']);
        $start   = microtime(true) + 1.5;
        $writing = $this->start([$write, 'ana@example.test', (string) ($start + $writeAfter), (string) $pause]);
        $erasing = $this->start(['erase', 'ana@example.test', (string) ($start + $eraseAfter)]);

        $wrote = $this->finish($writing);
        self::assertSame('erased', $this->finish($erasing));
        self::assertSame('', $this->call(['left', 'of Ana']), $wrote);
        self::assertSame('', $this->call(['left', 'edited by Ana']), $wrote);
        self::assertSame('5', $this->call(['count', 'luis@example.test']));
    }

    /**
     * @return iterable<string, array{string, int, float, float}>
     */
    public static function writes(): iterable
    {
        foreach (['delete', 'edit'] as $write) {
            yield $write . ' under its locks when the erasure begins' => [$write, 600, 0.2, 0.0];
            yield $write . ' at the same moment' => [$write, 0, 0.0, 0.0];
            yield $write . ' just after the erasure began' => [$write, 0, 0.0, 0.005];
        }
    }

    /**
     * An erasure and a purge lock the same conversations and messages in one order, the person's own ticket included:
     * neither ends in a deadlock.
     */
    #[DataProvider('pauses')]
    public function testAnErasureRacingAPurgeDeadlocksNeither(string $pause, float $eraseAfter): void
    {
        $this->call(['setup', '50']);
        $this->call(['ticket', 'ana@example.test']);
        $this->call(['place', 'ana@example.test']);
        $start   = microtime(true) + 1.5;
        $purging = $this->start(['purge', (string) $start, $pause]);
        $erasing = $this->start(['erase', 'ana@example.test', (string) ($start + $eraseAfter)]);

        self::assertStringStartsWith('0 ', $this->finish($purging));
        self::assertSame('erased', $this->finish($erasing));
        self::assertSame('', $this->call(['left', 'of Ana']));
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function pauses(): iterable
    {
        yield 'the erasure waits' => ['600', 0.2];
        yield 'at the same moment' => ['0', 0.0];
    }

    /**
     * Two people restore the same snapshot: the text only the dropped row had is kept once.
     */
    public function testTwoRestoresAtOnceKeepATextOnce(): void
    {
        $this->call(['setup', '1']);
        [$channel, $snapshot] = explode(' ', $this->call(['replaced']) . ' ');
        $this->call(['place', 'ana@example.test']);
        $start  = (string) (microtime(true) + 1.5);
        $first  = $this->start(['restore', $channel, $snapshot, $start]);
        $second = $this->start(['restore', $channel, $snapshot, $start]);

        $answers = [$this->finish($first), $this->finish($second)];
        self::assertCount(1, array_keys($answers, 'restored', true), implode(' / ', $answers));
        self::assertSame('0 1', $this->call(['bodies', 'from the first export']), implode(' / ', $answers));
        self::assertSame('1 0', $this->call(['bodies', 'from the second export']), implode(' / ', $answers));
    }

    /**
     * @param list<string> $arguments
     */
    private function call(array $arguments): string
    {
        return $this->finish($this->start($arguments));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{handle: resource, stdout: resource}
     */
    private function start(array $arguments): array
    {
        $pipes = [];
        // Local-only test: each child ends with its database lock wait, and the caller's run has a deadline.
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (local test, the child ends with its database lock wait)
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/legal_hold.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not start the race script.');
        }

        return ['handle' => $handle, 'stdout' => $pipes[1]];
    }

    /**
     * @param array{handle: resource, stdout: resource} $process
     */
    private function finish(array $process): string
    {
        $output = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        proc_close($process['handle']);

        return $output;
    }
}
