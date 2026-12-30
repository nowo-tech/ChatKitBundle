<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function fclose;
use function feof;
use function implode;
use function is_resource;
use function json_decode;
use function max;
use function microtime;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function sort;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;
use function stream_set_blocking;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.45 (contract "merge into native", section 8): real races and crashes between processes on a server database. A
 * native send while a `merge` chunk is written is never blocked (the chunk writes into the staging channel); a native
 * send during the seal keeps its place after everything (its position is stamped under the conversation lock); a seal,
 * a clearing, a chunk and a restore that die before their commit resume from the last checkpoint with nothing lost or
 * doubled. Use a throwaway database (the setup drops everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatImportHistoryRaceTest
 */
final class ChatImportHistoryRaceTest extends TestCase
{
    /** Positions of the imported rows (2020) are below this; every native one is above. */
    private const int NATIVE_FLOOR = 1_600_000_000_000_000;

    /** The longest a child may run (its lock waits end after 15 s: tests/Support/race/import_history.php). */
    private const int CHILD_SECONDS = 90;

    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testANativeSendDuringAMergeChunkIsNotBlocked(): void
    {
        $channel = $this->setupDatabase(4)['channel'];
        $run     = $this->call(['begin', $channel, 'merge'])['run'];
        $start   = microtime(true) + 1.5;
        $chunk   = $this->start(['chunk', $run, '0', '6', (string) $start, '1500']);
        $post    = $this->start(['post', 'bob@example.test', $channel, (string) ($start + 0.3)]);

        $posted = $this->finish($post);
        self::assertSame(['imported' => 6, 'duplicates' => 0], $this->finish($chunk)['result']);
        self::assertLessThan(900, $posted['ms'], 'D3: the chunk holds no lock of the live channel');
        $check = $this->check($channel);
        self::assertSame([], array_values(array_filter($check['timeline'], static fn (array $row): bool => str_starts_with($row[1], 'imported'))), 'staged, not shown');
        self::assertSame('posted during the run', $check['timeline'][count($check['timeline']) - 1][1]);

        $this->call(['seal', $run]);
        $this->sealed($run);
        $this->assertMerged($this->check($channel), 6, (int) $posted['id']);
    }

    public function testANativeSendDuringTheSealKeepsItsPlace(): void
    {
        $channel = $this->setupDatabase(4)['channel'];
        $run     = $this->call(['begin', $channel, 'merge'])['run'];
        $this->call(['chunk', $run, '0', '30']);
        $start = microtime(true) + 1.5;
        $seal  = $this->start(['seal', $run, (string) $start, '800']);
        $post  = $this->start(['post', 'bob@example.test', $channel, (string) ($start + 0.2)]);

        $posted = $this->finish($post);
        $this->finish($seal);
        $this->sealed($run);
        $this->assertMerged($this->check($channel), 30, (int) $posted['id']);
    }

    public function testAMergeSealResumesAfterACrash(): void
    {
        $channel = $this->setupDatabase(3)['channel'];
        $run     = $this->call(['begin', $channel, 'merge'])['run'];
        $this->call(['chunk', $run, '0', '60']);
        $first = $this->call(['seal', $run])['result'];
        self::assertSame([ChatImportChannelView::SEALING, 'merging'], [$first['state'], $first['phase']]);
        self::assertGreaterThan(0, $first['remaining'], 'several calls');
        self::assertSame(3, $this->exitCode(['advance', $run, 'crash']));
        $this->sealed($run);
        $check = $this->check($channel);
        $this->assertMerged($check, 60, null);
        self::assertSame(60, $check['refs'] - 1, 'one mapping per message (and the channel\'s)');
    }

    public function testAReplaceResumesAfterACrashInEveryPhase(): void
    {
        $setup   = $this->setupDatabase(60);
        $channel = $setup['channel'];
        $run     = $this->call(['begin', $channel, 'replace'])['run'];
        $first   = $this->call(['advance', $run])['result'];
        self::assertSame('clearing', $first['phase']);
        self::assertGreaterThan(0, $first['remaining'], 'several calls');
        self::assertSame(3, $this->exitCode(['advance', $run, 'crash']));
        $this->until($run, 'importing');
        $cleared = $this->check($channel);
        self::assertSame([], $cleared['timeline']);
        self::assertTrue($cleared['importing']);
        self::assertSame(1, $cleared['shadows']);

        self::assertSame(3, $this->exitCode(['chunk', $run, '0', '5', 'crash']));
        self::assertSame(['imported' => 5, 'duplicates' => 0], $this->call(['chunk', $run, '0', '5'])['result']);
        self::assertSame(['imported' => 0, 'duplicates' => 5], $this->call(['chunk', $run, '0', '5'])['result']);
        self::assertSame(3, $this->exitCode(['seal', $run, 'crash']));
        self::assertSame(ChatImportChannelView::SEALED, $this->call(['seal', $run])['result']['state']);

        $check = $this->check($channel);
        self::assertFalse($check['importing']);
        self::assertSame(['imported 0', 'imported 1', 'imported 2', 'imported 3', 'imported 4', 'chat.import.replaced_line', 'chat.import.line'], array_column($check['timeline'], 1));
        self::assertSame([true], array_values(array_unique(array_column($check['timeline'], 2))));
        self::assertSame(1, $check['shadows'], 'the snapshot');
        self::assertSame(count($setup['ids']) + 7, $check['messages'], 'every native kept (in the snapshot), none doubled');
    }

    public function testADiscardedReplaceRestoresAfterACrash(): void
    {
        $setup   = $this->setupDatabase(60);
        $channel = $setup['channel'];
        $run     = $this->call(['begin', $channel, 'replace'])['run'];
        $this->until($run, 'importing');
        $this->call(['chunk', $run, '0', '5']);
        $discard = $this->call(['discard', $run])['result'];
        self::assertSame('restoring', $discard['phase'], 'several calls');
        self::assertSame(3, $this->exitCode(['advance', $run, 'crash']));
        $this->until($run, 'discarded');

        $check = $this->check($channel);
        self::assertFalse($check['importing']);
        self::assertSame(0, $check['shadows']);
        $ids = array_column($check['timeline'], 0);
        sort($ids);
        self::assertSame($setup['ids'], $ids, 'FR-MG-206: the same rows, the same ids, nothing imported left');
        self::assertSame([false], array_values(array_unique(array_column($check['timeline'], 2))));
        $root = array_values(array_filter($check['timeline'], static fn (array $row): bool => $row[1] === 'n0'));
        self::assertCount(1, $root);
        self::assertSame(1, $root[0][5], 'thread counters');
        self::assertSame(count($setup['ids']), $check['messages']);
    }

    /**
     * @param array{timeline: list<array{int, string, bool, int, int|null, int}>, lastSortKey: int, shadows: int, messages: int} $check
     */
    private function assertMerged(array $check, int $imported, ?int $postedId): void
    {
        $timeline = $check['timeline'];
        $old      = array_values(array_filter($timeline, static fn (array $row): bool => $row[3] < self::NATIVE_FLOOR));
        self::assertCount($imported, $old, 'every imported row once, before the natives');
        self::assertCount($imported, array_unique(array_column($old, 1)));
        foreach ($old as $row) {
            self::assertTrue($row[2], 'history');
        }
        $native = array_values(array_filter($timeline, static fn (array $row): bool => $row[3] >= self::NATIVE_FLOOR));
        $ids    = array_column($native, 0);
        $sorted = $ids;
        sort($sorted);
        self::assertSame($sorted, $ids, 'native positions follow the commits (strictly increasing under the lock)');
        self::assertCount(count($native), array_unique(array_column($native, 3)));
        self::assertNotSame([], $native);
        self::assertGreaterThanOrEqual(max(array_column($native, 3)), $check['lastSortKey']);
        self::assertSame(0, $check['shadows'], 'staging gone');
        self::assertSame(count($timeline), $check['messages'], 'nothing left in staging');
        self::assertContains('chat.import.line', array_column($timeline, 1));
        if ($postedId !== null) {
            $posted = array_values(array_filter($timeline, static fn (array $row): bool => $row[0] === $postedId));
            self::assertCount(1, $posted);
            self::assertFalse($posted[0][2], 'a native stays native');
            $before = array_map(static fn (array $row): int => $row[3], array_filter($timeline, static fn (array $row): bool => $row[0] < $postedId));
            self::assertNotSame([], $before);
            self::assertGreaterThan(max($before), $posted[0][3]);
        }
    }

    private function sealed(string $run): void
    {
        $this->until($run, ChatImportChannelView::SEALED);
    }

    /**
     * Advances until the channel's phase is `$phase` (or its state: `sealed`, `discarded`).
     */
    private function until(string $run, string $phase): void
    {
        for ($call = 0; $call < 200; ++$call) {
            $view = $this->call(['advance', $run])['result'];
            if ($view['phase'] === $phase || ($view['state'] === $phase && $phase !== ChatImportChannelView::IMPORTING)) {
                return;
            }
        }
        self::fail('never ' . $phase);
    }

    /**
     * Fresh schema, Ana and Bob (admins of the private channel `ops`), `$natives` messages of Ana (`n0` with a reply).
     *
     * @return array{channel: string, ids: list<int>}
     */
    private function setupDatabase(int $natives): array
    {
        /** @var array{channel: string, ids: list<int>} $answer */
        $answer = $this->call(['setup', (string) $natives]);

        return $answer;
    }

    /**
     * @return array{importing: bool, lastSortKey: int, timeline: list<array{int, string, bool, int, int|null, int}>, shadows: int, messages: int, refs: int}
     */
    private function check(string $channel): array
    {
        /** @var array{importing: bool, lastSortKey: int, timeline: list<array{int, string, bool, int, int|null, int}>, shadows: int, messages: int, refs: int} $answer */
        $answer = $this->call(['check', $channel]);

        return $answer;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(array $arguments): array
    {
        return $this->finish($this->start($arguments));
    }

    /**
     * @param list<string> $arguments
     */
    private function exitCode(array $arguments): int
    {
        $process = $this->start($arguments);
        $this->drain($process);

        return proc_close($process['handle']);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{handle: resource, stdout: resource, command: string}
     */
    private function start(array $arguments): array
    {
        $pipes = [];
        // Local-only test: each child ends with its database lock wait, and the caller's run has a deadline.
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (local test, the child ends with its database lock wait)
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/import_history.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not start the race script.');
        }

        return ['handle' => $handle, 'stdout' => $pipes[1], 'command' => implode(' ', $arguments)];
    }

    /**
     * The child's whole output, within CHILD_SECONDS: a child that is still running then is killed and the test fails
     * naming it (a hang never runs into the CI step's timeout with no name).
     *
     * @param array{handle: resource, stdout: resource, command: string} $process
     */
    private function drain(array $process): string
    {
        stream_set_blocking($process['stdout'], false);
        $output   = '';
        $deadline = microtime(true) + self::CHILD_SECONDS;
        while (true) {
            $output .= (string) stream_get_contents($process['stdout']);
            // The child's stdout closes when it exits (its exit code stays for proc_close()).
            if (feof($process['stdout'])) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process['handle'], 9);
                fclose($process['stdout']);
                proc_close($process['handle']);
                self::fail(sprintf('The race child "%s" ran for more than %d s.', $process['command'], self::CHILD_SECONDS));
            }
            usleep(20_000);
        }
        fclose($process['stdout']);

        return $output;
    }

    /**
     * @param array{handle: resource, stdout: resource, command: string} $process
     *
     * @return array<string, mixed>
     */
    private function finish(array $process): array
    {
        $output = $this->drain($process);
        $code   = proc_close($process['handle']);
        self::assertSame(0, $code, $output);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($output, true, 16, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
