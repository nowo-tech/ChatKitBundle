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
use function is_resource;
use function json_decode;
use function microtime;
use function proc_close;
use function proc_open;
use function sort;
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.39 (spec 024, audit ZPE-L1): real races between two processes on an import target, on a server database (MySQL /
 * MariaDB REPEATABLE READ take their snapshot at the first plain read; the unit locks first, so what commits during its
 * wait is seen). Two runs of different actors on one channel: one imports, the other is `channel_busy`. A demotion or a
 * person's message that commits while the import waits for the channel is seen: `target_forbidden`,
 * `channel_has_native_messages`. Use a throwaway database (the setup drops everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatImporterTargetRaceTest
 */
final class ChatImporterTargetRaceTest extends TestCase
{
    private const int ROUNDS = 3;

    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testTwoRunsOfDifferentActorsOnOneTargetImportOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid  = $this->setupDatabase();
            $start = microtime(true) + 1.5;
            $first = $this->start(['import', 'ana@example.test', 'slack:T1:C1', $uuid, (string) $start, '600']);
            $late  = $this->start(['import', 'bob@example.test', 'slack:T1:C2', $uuid, (string) ($start + 0.2)]);

            $results = [$this->finish($first), $this->finish($late)];
            sort($results);
            self::assertSame([ChatImportException::CHANNEL_BUSY, ChatImportChannelView::TARGET_EXISTING], $results, "round {$round}");
            self::assertSame(1, $this->rows('nowo_chat_import_channel'), "round {$round}");
            self::assertSame(1, $this->rows('nowo_chat_import_ref'), "round {$round}");
        }
    }

    public function testADemotionDuringTheWaitIsSeen(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $start  = microtime(true) + 1.5;
            $demote = $this->start(['demote', 'bob@example.test', $uuid, (string) $start, '600']);
            $import = $this->start(['import', 'bob@example.test', 'slack:T1:C1', $uuid, (string) ($start + 0.2)]);

            self::assertSame('demote', $this->finish($demote), "round {$round}");
            self::assertSame(ChatImportException::TARGET_FORBIDDEN, $this->finish($import), "round {$round}");
            self::assertSame(0, $this->rows('nowo_chat_import_channel'), "round {$round}");
        }
    }

    public function testAMessageDuringTheWaitIsSeen(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $start  = microtime(true) + 1.5;
            $post   = $this->start(['post', 'bob@example.test', $uuid, (string) $start, '600']);
            $import = $this->start(['import', 'ana@example.test', 'slack:T1:C1', $uuid, (string) ($start + 0.2)]);

            self::assertSame('post', $this->finish($post), "round {$round}");
            self::assertSame(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES, $this->finish($import), "round {$round}");
            self::assertSame(0, $this->rows('nowo_chat_import_channel'), "round {$round}");
        }
    }

    /**
     * Fresh schema, Ana and Bob (both admins of the private channel `ops`); the channel's uuid.
     */
    private function setupDatabase(): string
    {
        $process = $this->start(['setup']);
        $uuid    = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        self::assertSame(0, proc_close($process['handle']), 'setup failed');

        return $uuid;
    }

    private function rows(string $table): int
    {
        $process = $this->start(['count', $table]);
        $output  = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        proc_close($process['handle']);

        return (int) $output;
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
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/import_target.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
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
        /** @var array{result: string} $decoded */
        $decoded = json_decode($output, true, 4, JSON_THROW_ON_ERROR);

        return $decoded['result'];
    }
}
