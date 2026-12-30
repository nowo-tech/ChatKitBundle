<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;
use function fclose;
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
     * The message is a tombstone with its kept text whichever of the two came first.
     */
    public function testAPurgeRacingADeleteLosesNoKeptText(): void
    {
        $this->call(['setup', '20']);
        $this->call(['place', 'ana@example.test']);
        $start  = microtime(true) + 1.5;
        $purge  = $this->start(['purge', (string) $start, '500']);
        $delete = $this->start(['delete', 'ana@example.test', (string) ($start + 0.2)]);

        self::assertStringStartsWith('0 ', $this->finish($purge));
        $uuid = $this->finish($delete);
        self::assertSame('of Ana', $this->call(['kept', $uuid]), $uuid);
        self::assertSame('19', $this->call(['count', 'ana@example.test']));
        // The next run keeps it too.
        self::assertStringStartsWith('0 ', $this->call(['purge', '0']));
        self::assertSame('of Ana', $this->call(['kept', $uuid]));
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
