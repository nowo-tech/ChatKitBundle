<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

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
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.47: a discard of an imported direct conversation against a re-import of its key, in two processes on a server
 * database. Whichever takes the channel's lock first, the other never brings it back: an import that waited for a
 * discard ends with `channel_discarded` (after one `conflict` retry) and creates nothing; a discard that waited for an
 * import that opened the conversation is `channel_busy` and deletes nothing. Use a throwaway database (the setup drops
 * everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatImportedDirectRaceTest
 */
final class ChatImportedDirectRaceTest extends TestCase
{
    private const int ROUNDS = 3;

    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testAnImportThatWaitsForADiscardNeverBringsItBack(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid    = $this->setupDatabase();
            $start   = microtime(true) + 1.5;
            $discard = $this->start(['discard', $uuid, (string) $start, '600']);
            $import  = $this->start(['import', 'ana@example.test', (string) ($start + 0.2)]);

            self::assertSame('discarded', $this->finish($discard), "round {$round}");
            self::assertSame('channel_discarded', $this->finish($import), "round {$round}");
            self::assertSame(0, $this->rows('nowo_chat_channel'), "round {$round}: nothing created again");
            self::assertSame(0, $this->rows('nowo_chat_message'), "round {$round}");
            self::assertSame(0, $this->rows('nowo_chat_channel_rule'), "round {$round}");
        }
    }

    public function testADiscardThatWaitsForAnImportIsBusy(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid     = $this->setupDatabase();
            $messages = $this->rows('nowo_chat_message');
            $start    = microtime(true) + 1.5;
            $import   = $this->start(['import', 'ana@example.test', (string) $start, '600']);
            $discard  = $this->start(['discard', $uuid, (string) ($start + 0.2)]);

            self::assertSame('existing', $this->finish($import), "round {$round}");
            self::assertSame('channel_busy', $this->finish($discard), "round {$round}");
            self::assertSame(1, $this->rows('nowo_chat_channel'), "round {$round}: nothing deleted");
            self::assertSame($messages, $this->rows('nowo_chat_message'), "round {$round}");
            self::assertSame(2, $this->rows('nowo_chat_channel_rule'), "round {$round}: nobody added");
        }
    }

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
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/imported_direct.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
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
