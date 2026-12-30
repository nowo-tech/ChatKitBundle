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
 * 2.40 (spec 025): real races between two processes of different people on a server database (MySQL / MariaDB
 * REPEATABLE READ take their snapshot at the first plain read). A message sent while a delete holds the channel is
 * refused and nothing is written; a delete that waits for a message counts it. The message takes a shared lock on the
 * channel row before the conversation's lock, so the order is the delete's and no lock cycle forms. Use a throwaway
 * database (the setup drops everything in it):
 *
 *     CHAT_KIT_RACE_DATABASE_URL='mysql://root:pass@db:3306/race?serverVersion=8.4.0&charset=utf8mb4' vendor/bin/phpunit --filter ChatChannelTrashProcessRaceTest
 */
final class ChatChannelTrashProcessRaceTest extends TestCase
{
    private const int ROUNDS = 3;

    protected function setUp(): void
    {
        if (TestKernel::databaseUrl() === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a server database.');
        }
    }

    public function testAMessageSentWhileADeleteHoldsTheChannelIsRefused(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $lines  = $this->rows('nowo_chat_message');
            $start  = microtime(true) + 1.5;
            $delete = $this->start(['delete', 'ana@example.test', $uuid, (string) $start, '600']);
            $send   = $this->start(['send', 'bob@example.test', $uuid, (string) ($start + 0.2)]);

            self::assertSame(['result' => 'deleted', 'messages' => $lines], $this->finish($delete), "round {$round}");
            self::assertSame('not_found', $this->finish($send)['result'], "round {$round}");
            self::assertSame($lines, $this->rows('nowo_chat_message'), "round {$round}: nothing written");
        }
    }

    public function testADeleteThatWaitsForAMessageCountsIt(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $lines  = $this->rows('nowo_chat_message');
            $start  = microtime(true) + 1.5;
            $send   = $this->start(['send', 'bob@example.test', $uuid, (string) $start, '600']);
            $delete = $this->start(['delete', 'ana@example.test', $uuid, (string) ($start + 0.2)]);

            self::assertSame('sent', $this->finish($send)['result'], "round {$round}");
            self::assertSame(['result' => 'deleted', 'messages' => $lines + 1], $this->finish($delete), "round {$round}");
        }
    }

    /**
     * Audit ZPG-M1: the channel-row lookup of a write happens before its unit, so the unit's snapshot starts after the
     * conversation's lock: a thread reply that waited for its root's delete sees the root deleted (as before 2.40).
     */
    public function testAThreadReplyThatWaitsForItsRootsDeleteIsNotThreadable(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $root   = $this->printed(['root', 'ana@example.test', $uuid]);
            $lines  = $this->rows('nowo_chat_message');
            $start  = microtime(true) + 1.5;
            $delete = $this->start(['unroot', 'ana@example.test', $uuid, (string) $start, '600', $root]);
            $reply  = $this->start(['reply', 'bob@example.test', $uuid, (string) ($start + 0.2), '0', $root]);

            self::assertSame('deleted', $this->finish($delete)['result'], "round {$round}");
            self::assertSame('not_threadable', $this->finish($reply)['result'], "round {$round}");
            self::assertSame($lines, $this->rows('nowo_chat_message'), "round {$round}: no reply under the deleted root");
        }
    }

    /**
     * Audit ZPG-L3: a settings change by an admin demoted while it waited for the channel's lock is refused (the rules
     * are read again under the lock).
     */
    public function testARenameByAnAdminDemotedWhileItWaitedIsRefused(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $uuid   = $this->setupDatabase();
            $start  = microtime(true) + 1.5;
            $demote = $this->start(['demote', 'ana@example.test', $uuid, (string) $start, '600', 'bob@example.test']);
            $rename = $this->start(['rename', 'bob@example.test', $uuid, (string) ($start + 0.2)]);

            self::assertSame('demoted', $this->finish($demote)['result'], "round {$round}");
            self::assertSame('manage_forbidden', $this->finish($rename)['result'], "round {$round}");
        }
    }

    /**
     * Fresh schema, Ana and Bob (both admins) of the public channel `ops`; the channel's uuid.
     */
    private function setupDatabase(): string
    {
        $process = $this->start(['setup']);
        $uuid    = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        self::assertSame(0, proc_close($process['handle']), 'setup failed');

        return $uuid;
    }

    /**
     * @param list<string> $arguments
     */
    private function printed(array $arguments): string
    {
        $process = $this->start($arguments);
        $output  = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        self::assertSame(0, proc_close($process['handle']), 'the script failed');

        return $output;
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
        $handle = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/race/channel_trash.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not start the race script.');
        }

        return ['handle' => $handle, 'stdout' => $pipes[1]];
    }

    /**
     * @param array{handle: resource, stdout: resource} $process
     *
     * @return array{result: string, messages: int|null}
     */
    private function finish(array $process): array
    {
        $output = (string) stream_get_contents($process['stdout']);
        fclose($process['stdout']);
        proc_close($process['handle']);
        /** @var array{result: string, messages: int|null} $decoded */
        $decoded = json_decode($output, true, 4, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
