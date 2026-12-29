<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;
use function fclose;
use function fgets;
use function fwrite;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.50 (audit ZRW-M1): a facade call never writes into a run another process finished, whatever copy of the run its own
 * process holds: `run_finished`, nothing written, and the external key stays free for the next run. On a server database;
 * use a throwaway one (the setup drops everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatImporterFinishedRunRaceTest
 */
final class ChatImporterFinishedRunRaceTest extends TestCase
{
    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testACallAfterAnotherProcessFinishedTheRunWritesNothing(): void
    {
        self::assertSame('setup', $this->call(['setup']));
        $holder = $this->start(['hold', 'job-1', 'slack:T1:C1']);
        self::assertSame("ready\n", fgets($holder['stdout']));
        self::assertSame('swept', $this->call(['finish']));
        fwrite($holder['stdin'], "go\n");
        self::assertSame(ChatImportException::RUN_FINISHED, $this->finish($holder));
        self::assertSame('0', $this->call(['count', 'nowo_chat_import_channel']));
        self::assertSame('0', $this->call(['count', 'nowo_chat_channel']));
        // The key is free for the next run.
        self::assertSame(ChatImportChannelView::TARGET_CREATED, $this->call(['import', 'job-2', 'slack:T1:C1']));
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
     * @return array{handle: resource, stdin: resource, stdout: resource}
     */
    private function start(array $arguments): array
    {
        $pipes = [];
        // Local-only test: each child ends with its database lock wait, and the caller's run has a deadline.
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/import_finished.php', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not start the race script.');
        }

        return ['handle' => $handle, 'stdin' => $pipes[0], 'stdout' => $pipes[1]];
    }

    /**
     * @param array{handle: resource, stdin: resource, stdout: resource} $process
     */
    private function finish(array $process): string
    {
        fclose($process['stdin']);
        $output = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        proc_close($process['handle']);
        /** @var array{result: string} $decoded */
        $decoded = json_decode($output, true, 4, JSON_THROW_ON_ERROR);

        return $decoded['result'];
    }
}
