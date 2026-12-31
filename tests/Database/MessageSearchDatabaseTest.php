<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Database;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Command\ChatSearchBackfillCommand;
use Nowo\ChatKitBundle\Command\ChatSearchIndexCommand;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Search\ChatSearchIndex;
use Nowo\ChatKitBundle\Search\ChatSearchText;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Database\Support\SecondConnection;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

use function array_diff;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function implode;
use function intval;
use function json_encode;
use function ltrim;
use function parse_url;
use function preg_match;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;

use const PHP_URL_PATH;

/**
 * 1.37 (spec 002): message search on real servers (MySQL 8.4 and 9.7, MariaDB 11.4, PostgreSQL 16; job "Load readiness",
 * `CHAT_KIT_RACE_DATABASE_URL`): the index (mapped FULLTEXT on MySQL / MariaDB, `CONCURRENTLY` GIN on PostgreSQL) is
 * built, used by the planner and never dropped by a schema diff; the engines match prefixes, every word, short words and
 * punctuation through LIKE, never pass an operator through; the permission filter holds; and a build blocked by another
 * session's lock stops with CONFLICT_001, nothing half-built. The schema is only updated (never dropped), so the other
 * tests of the suite keep theirs.
 */
final class MessageSearchDatabaseTest extends TestCase
{
    private TestKernel $kernel;

    private EntityManagerInterface $em;

    private ?SecondConnection $other = null;

    protected function setUp(): void
    {
        $url = TestKernel::databaseUrl();
        if ($url === null) {
            self::markTestSkipped('Set CHAT_KIT_RACE_DATABASE_URL to a throwaway server database (MySQL or PostgreSQL).');
        }
        $database = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
            throw new RuntimeException(sprintf('Refusing to use database "%s": the test deletes its rows.', $database));
        }
        $this->kernel = new TestKernel(['profiles' => ['default' => ['search' => ['enabled' => true]]]]);
        $this->kernel->boot();
        $em = $this->kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        // Add what is missing (the FULLTEXT index on MySQL / MariaDB), never drop: the other tests' own tables stay.
        foreach ((new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()) as $sql) {
            if (preg_match('/^DROP (TABLE|SEQUENCE)\b/i', $sql) !== 1) {
                $em->getConnection()->executeStatement($sql);
            }
        }
        foreach (['nowo_chat_message_link', 'nowo_chat_message_mention', 'nowo_chat_reaction', 'nowo_chat_message_revision', 'nowo_chat_message_held', 'nowo_chat_saved_message', 'nowo_chat_thread_read', 'nowo_chat_read_mark', 'nowo_chat_message', 'nowo_chat_conversation_link', 'nowo_chat_participant', 'nowo_chat_ticket_counter', 'nowo_chat_conversation', 'nowo_chat_quick_reply', 'nowo_chat_user_settings', 'nowo_chat_idempotency', 'test_user'] as $table) {
            if ($this->connection()->createSchemaManager()->tablesExist([$table])) {
                $this->connection()->executeStatement('DELETE FROM ' . $table);
            }
        }
        if ($this->index()->state() !== ChatSearchIndex::READY) {
            self::assertSame(0, $this->command(['--force' => true])->getStatusCode());
        }
    }

    protected function tearDown(): void
    {
        $this->other?->close();
        $this->other = null;
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
    }

    public function testTheIndexIsBuiltUsedAndNeverDroppedByADiff(): void
    {
        $index = $this->index();
        self::assertSame(ChatSearchIndex::READY, $index->state());
        // A schema diff of the mapping keeps it (mapped on MySQL / MariaDB, invisible to DBAL on PostgreSQL).
        $diff = (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());
        self::assertSame([], array_values(array_filter($diff, static fn (string $sql): bool => str_contains($sql, $index->name()))), implode("\n", $diff));
        // Audit VA-4: with search turned off, a diff keeps the index that exists.
        $off = new TestKernel(['profiles' => ['default' => ['search' => ['enabled' => false]]]]);
        $off->boot();
        $offManager = $off->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($offManager instanceof EntityManagerInterface);
        $offDiff = (new SchemaTool($offManager))->getUpdateSchemaSql($offManager->getMetadataFactory()->getAllMetadata());
        $off->shutdown();
        self::assertSame([], array_values(array_filter($offDiff, static fn (string $sql): bool => str_contains($sql, $index->name()))), implode("\n", $offDiff));
        // The command: the state and the SQL; --force again is a no-op.
        $output = $this->command([])->getDisplay();
        self::assertStringContainsString($index->name(), $output);
        self::assertStringContainsString('ready', $output);
        self::assertStringContainsString($this->mysql() ? 'CREATE FULLTEXT INDEX' : 'CREATE INDEX CONCURRENTLY IF NOT EXISTS', $output);
        self::assertStringContainsString('already there', $this->command(['--force' => true])->getDisplay());
        // Dropped and built again.
        self::assertSame(0, $this->command(['--force' => true, '--drop' => true])->getStatusCode());
        self::assertSame(ChatSearchIndex::MISSING, $index->state());
        self::assertStringContainsString('Nothing to drop', $this->command(['--force' => true, '--drop' => true])->getDisplay());
        self::assertSame(0, $this->command(['--force' => true])->getStatusCode());
        self::assertSame(ChatSearchIndex::READY, $index->state());

        // The planner uses it for a full-text match.
        $table = $index->table();
        if ($this->mysql()) {
            // MySQL 9.7 answers a plain EXPLAIN in TREE format (explain_format); MariaDB has no FORMAT=TRADITIONAL.
            $mariadb = str_contains((string) $this->connection()->fetchOne('SELECT VERSION()'), 'MariaDB');
            $plan    = $this->connection()->fetchAllAssociative(($mariadb ? 'EXPLAIN' : 'EXPLAIN FORMAT=TRADITIONAL') . " SELECT id FROM {$table} WHERE MATCH (search_text) AGAINST ('+invoice*' IN BOOLEAN MODE)");
            self::assertSame($index->name(), $plan[0]['key'] ?? null);
        } else {
            $this->connection()->executeStatement('SET enable_seqscan = off');
            $plan = implode("\n", $this->connection()->fetchFirstColumn("EXPLAIN SELECT id FROM {$table} WHERE to_tsvector('simple'::regconfig, search_text) @@ to_tsquery('simple'::regconfig, 'invoice:*')"));
            $this->connection()->executeStatement('SET enable_seqscan = on');
            self::assertStringContainsString($index->name(), $plan);
        }
    }

    public function testEnginesAndPermissions(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $eve  = $this->user('Eve');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $a    = $chat->send($luis, $dm, 'The invoice for March is ready, order C-12');
        $b    = $chat->send($ana, $dm, 'Invoices arrive monthly; ok?');
        $c    = $chat->send($ana, $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'Channel invoice 2026 notes');
        $d    = $chat->send($eve, $chat->openDirect($luis, $eve), 'Hidden invoice of Eve');
        $e    = $chat->send($ana, $chat->openSupport($ana), 'Support invoice from Ana');
        $chat->send($luis, $dm, 'nothing relevant');

        self::assertSame($this->uuids([$a, $b, $c, $e]), $this->find($ana, 'invoice'), 'prefix: invoice also finds Invoices');
        self::assertSame($this->uuids([$a, $b, $c, $d]), $this->find($luis, 'invoice'));
        self::assertSame($this->uuids([$a]), $this->find($ana, 'invoice march'), 'every word');
        self::assertSame($this->uuids([$a]), $this->find($ana, 'order C-12'), 'punctuation through LIKE, next to an indexed word');
        self::assertSame([], $this->find($ana, 'C-12'), 'audit VA-7: no indexable word, no table scan: no rows');
        // Audit VA2-6: that answer is the empty answer, byte for byte.
        self::assertSame($this->answer($ana, 'zzzznothing'), $this->answer($ana, 'C-12'));
        self::assertSame('{"items":[],"next":null}', $this->answer($ana, 'C-12'));
        self::assertSame($this->uuids([$b]), $this->find($ana, 'ok invoices'), 'a short word through LIKE on MySQL');
        self::assertSame($this->uuids([$c]), $this->find($ana, '2026'), 'digits');
        // Boolean-mode and tsquery operators are plain text: no error, no widening.
        foreach (['+invoice -march', '"invoice" (march)', 'invoice:* | march', 'invoice & !march', "inv'oice", 'march* <ready> ~order @2'] as $text) {
            $this->find($ana, $text);
        }
        self::assertSame([], $this->find($ana, 'invoice -march'), '"-march" is a word that is not there');
        self::assertSame([], $this->find($ana, 'hidden'));
    }

    /**
     * 2.31 (client API, CK-CLIENT-SEARCH): searchWithin() on the real servers — the web's rows narrowed by the call's
     * scope, never more; the id cursor goes past rows the scope leaves out, so the list never ends early; `%`, `_` and
     * `!` stay plain text in the SQL of every engine (the shared text condition).
     */
    public function testClientSearchIsTheWebSearchNarrowed(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $search  = $this->get(ChatMessageSearch::class);
        $dm      = $chat->openDirect($ana, $luis);
        $channel = $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $old     = $chat->send($luis, $dm, 'Lantern discount of 50% for March');
        $five    = $chat->send($luis, $dm, 'Lantern discount of 500 for March');
        $bang    = $chat->send($luis, $dm, 'Lantern discount of 50!x for March');
        for ($i = 0; $i < ChatMessageSearch::MAX_ROUNDS * 2 + 1; ++$i) {
            $chat->send($ana, $channel, 'Lantern in the channel ' . $i);
        }
        $new = $chat->send($luis, $dm, 'Lantern of today');

        // The SQL text condition alone (no per-row check after it): the wildcards and the escape character are literal.
        foreach ([['discount 50%', [$old]], ['discount 50!', [$bang]], ['discount 5_0', []]] as [$text, $expected]) {
            $qb = $search->readableQuery($ana);
            self::assertTrue($search->matchWords($qb, $search->query($text)->words));
            $ids = array_map(intval(...), $qb->executeQuery()->fetchFirstColumn());
            self::assertSame($this->sortedIds(array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $expected)), $this->sortedIds($ids), $text);
        }

        // Narrowed to the direct conversation, two rows a page: the channel's rows never end the list.
        $direct = static fn (ChatConversation $conversation): bool => $conversation->isDirect();
        $found  = [];
        $before = null;
        $pages  = 0;
        do {
            $run    = $search->searchWithin($ana, $search->query('lantern'), $direct, null, $before, 2);
            $found  = [...$found, ...array_map(static fn (ChatMessageSearchHit $hit): string => $hit->messageUuid, $run->page->hits)];
            $before = $run->nextId;
            ++$pages;
        } while ($before !== null && $pages < 20);
        sort($found);
        self::assertSame($this->uuids([$old, $five, $bang, $new]), $found);
        self::assertSame([], array_values(array_diff($found, $this->find($ana, 'lantern'))), 'a subset of the web');
        self::assertCount(4 + ChatMessageSearch::MAX_ROUNDS * 2 + 1, $search->search($ana, $search->query('lantern'), 50)->hits);
        self::assertGreaterThan(1, $pages);
    }

    /**
     * Audit VA2 PoC on the real servers: padding rows whose raw text holds the word only in a code span or a link URL,
     * then a hidden `#reference` title elsewhere: the answer is byte-identical with and without it.
     */
    public function testPaddingCannotProbeHiddenTitles(): void
    {
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $mia    = $this->user('Mia');
        $chat   = $this->get(ChatService::class);
        $target = $chat->send($ana, $chat->openDirect($ana, $luis), 'placeholder without the word');
        $pad    = $chat->openDirect($luis, $mia);
        for ($i = 0; $i < 4; ++$i) {
            $chat->send($luis, $pad, 'note `#[falcon](task:999)`');
        }
        for ($i = 0; $i < 5; ++$i) {
            $chat->send($luis, $pad, 'see [here](https://falcon.example/)');
        }
        $absent = $this->answer($luis, 'falcon', 2);
        $body   = 'see #[Falcon acquisition](task:2)';
        $this->connection()->executeStatement('UPDATE nowo_chat_message SET body = ?, search_text = ? WHERE id = ?', [$body, ChatSearchText::indexable($body), $target->getId()]);
        self::assertSame('{"items":[],"next":null}', $absent);
        self::assertSame($absent, $this->answer($luis, 'falcon', 2));
        self::assertSame($absent, $this->answer($luis, 'falc', 2));
    }

    /**
     * Audit VA2-6: a host that never enabled search gets no index from a diff (MySQL / MariaDB: the listener maps it
     * only while it exists; PostgreSQL: never in a diff).
     */
    public function testAHostThatNeverEnabledSearchGetsNoIndex(): void
    {
        self::assertSame(0, $this->command(['--force' => true, '--drop' => true])->getStatusCode());
        $off = new TestKernel(['profiles' => ['default' => ['search' => ['enabled' => false]]]]);
        $off->boot();
        $manager = $off->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($manager instanceof EntityManagerInterface);
        $diff = (new SchemaTool($manager))->getUpdateSchemaSql($manager->getMetadataFactory()->getAllMetadata());
        $off->shutdown();
        $name = $this->index()->name();
        self::assertSame([], array_values(array_filter($diff, static fn (string $sql): bool => str_contains($sql, $name))), implode("\n", $diff));
        self::assertSame(ChatSearchIndex::MISSING, $this->index()->state());
        self::assertSame(0, $this->command(['--force' => true])->getStatusCode());
    }

    /**
     * The backfill on a real server: a second session holds a write lock on one row of the batch; the batch gives up
     * after a second with CONFLICT_001 (exit 75), keeps the batches before it, and the next run finishes.
     */
    public function testABackfillBlockedByAnotherSessionAnswersConflict001(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $ids  = [];
        for ($i = 0; $i < 4; ++$i) {
            $ids[] = (int) $chat->send($luis, $dm, 'legacy line ' . $i)->getId();
        }
        $this->connection()->executeStatement('UPDATE nowo_chat_message SET search_text = NULL');
        $other = $this->other = new SecondConnection((string) TestKernel::databaseUrl());
        self::assertSame('OK', $other->execute($this->mysql() ? 'START TRANSACTION' : 'BEGIN'));
        self::assertSame('OK', $other->execute('UPDATE nowo_chat_message SET body = body WHERE id = ' . $ids[3]));
        $this->connection()->executeStatement($this->mysql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'");

        $tester = new CommandTester($this->get(ChatSearchBackfillCommand::class));
        self::assertSame(ChatSearchBackfillCommand::CONFLICT, $tester->execute(['--batch' => '2']), $tester->getDisplay());
        self::assertStringContainsString('CONFLICT_001', $tester->getDisplay());
        self::assertStringContainsString('--after-id=' . $ids[1], $tester->getDisplay());
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE search_text IS NOT NULL'), 'the first batch is kept');

        $other->execute('ROLLBACK');
        self::assertSame(0, $tester->execute(['--after-id' => (string) $ids[1]]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE search_text IS NULL'));
        self::assertSame($this->sortedIds($ids), $this->sortedIds(array_map(intval(...), $this->connection()->fetchFirstColumn("SELECT id FROM nowo_chat_message WHERE search_text LIKE 'legacy line %'"))));
    }

    /**
     * Audit VA4-2: a batch locks only its own rows (by id), never a range of the primary key, so a message sent while a
     * sparse batch holds its locks is not held back (MySQL 8.4 / MariaDB 11.4 next-key locks; PostgreSQL has none).
     */
    public function testABackfillBatchNeverHoldsBackNewMessages(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($ana, $luis);
        $ids  = [];
        for ($i = 0; $i < 6; ++$i) {
            $ids[] = (int) $chat->send($luis, $dm, 'line ' . $i)->getId();
        }
        // A sparse batch: two of six rows still need a search text, a batch of 500 (the scan would reach the end).
        $this->connection()->executeStatement('UPDATE nowo_chat_message SET search_text = NULL WHERE id IN (?, ?)', [$ids[1], $ids[4]]);
        [$find, $read] = ChatSearchBackfillCommand::statements($this->em, 500);
        $candidates    = array_map(intval(...), $this->connection()->fetchFirstColumn($find, [0]));
        self::assertSame([$ids[1], $ids[4]], $candidates);
        $this->connection()->beginTransaction();
        $locked = $this->connection()->fetchAllAssociative($read, [$candidates], [ArrayParameterType::INTEGER]);
        self::assertCount(2, $locked);

        $other = $this->other = new SecondConnection((string) TestKernel::databaseUrl());
        $other->execute($this->mysql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'");
        $conversation = (int) $this->connection()->fetchOne('SELECT conversation_id FROM nowo_chat_message WHERE id = ?', [$ids[0]]);
        $now          = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $insert       = sprintf("INSERT INTO nowo_chat_message (uuid, conversation_id, kind, body, body_html, search_text, created_at, thread_reply_count, forwarded) VALUES ('%s', %d, 'text', 'new', '<p>new</p>', 'new', '%s', 0, %s)", Uuid::v4()->toRfc4122(), $conversation, $now, $this->mysql() ? '0' : 'false');
        self::assertSame('OK', $other->execute($insert), 'a new message is not held back by the batch');
        // An edit of a row of the batch does wait for it (and gives up after the second here).
        self::assertStringStartsWith('ERR', $other->execute('UPDATE nowo_chat_message SET body = body WHERE id = ' . $ids[1]));
        $this->connection()->rollBack();
    }

    /**
     * Audit VA3-5: on PostgreSQL the index of pre-release builds (on `body`) is dropped by `--force` and `--drop`.
     */
    public function testThePreReleaseIndexIsDroppedOnPostgres(): void
    {
        if ($this->mysql()) {
            self::assertFalse($this->index()->legacyIndexExists());

            return;
        }
        $legacy = "CREATE INDEX IF NOT EXISTS idx_nowo_chat_message_body_fts ON nowo_chat_message USING GIN (to_tsvector('simple'::regconfig, body))";
        $this->connection()->executeStatement($legacy);
        self::assertTrue($this->index()->legacyIndexExists());
        self::assertStringContainsString('pre-release', $this->command(['--force' => true])->getDisplay());
        self::assertFalse($this->index()->legacyIndexExists());
        $this->connection()->executeStatement($legacy);
        self::assertSame(0, $this->command(['--force' => true, '--drop' => true])->getStatusCode());
        self::assertFalse($this->index()->legacyIndexExists());
        self::assertSame(0, $this->command(['--force' => true])->getStatusCode());
    }

    public function testABuildBlockedByAnotherSessionAnswersConflict001(): void
    {
        $index = $this->index();
        self::assertSame(0, $this->command(['--force' => true, '--drop' => true])->getStatusCode());
        $this->user('Ana');
        $other = $this->other = new SecondConnection((string) TestKernel::databaseUrl());
        // The other session holds a write lock on the message table in an open transaction: the build must wait for it
        // (metadata lock on MySQL / MariaDB, the writers' lock for PostgreSQL's CONCURRENTLY) and gives up after a second.
        self::assertSame('OK', $other->execute($this->mysql() ? 'START TRANSACTION' : 'BEGIN'));
        self::assertSame('OK', $other->execute('UPDATE ' . $index->table() . ' SET body = body WHERE 1 = 0'));
        $this->connection()->executeStatement($this->mysql() ? 'SET SESSION lock_wait_timeout = 1' : "SET lock_timeout = '1s'");

        $tester = $this->command(['--force' => true]);
        self::assertSame(ChatSearchIndexCommand::CONFLICT, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('CONFLICT_001', $tester->getDisplay());
        self::assertNotSame(ChatSearchIndex::READY, $index->state());

        $other->execute('ROLLBACK');
        $this->connection()->executeStatement($this->mysql() ? 'SET SESSION lock_wait_timeout = 31536000' : 'SET lock_timeout = 0');
        // Run again: an INVALID index left by the failed CONCURRENTLY build is dropped first.
        $again = $this->command(['--force' => true]);
        self::assertSame(0, $again->getStatusCode(), 'connection still usable, index built');
        self::assertStringContainsString($this->mysql() ? 'missing' : 'invalid', $again->getDisplay(), $again->getDisplay());
        self::assertSame(ChatSearchIndex::READY, $index->state());
    }

    /**
     * The JSON the endpoint would send for a search (items and next), for byte comparisons.
     */
    private function answer(ChatUserInterface $user, string $text, ?int $limit = null): string
    {
        $search = $this->get(ChatMessageSearch::class);
        $page   = $search->search($user, $search->query($text), $limit);

        return (string) json_encode(['items' => array_map(static fn (ChatMessageSearchHit $hit): array => $hit->toArray(), $page->hits), 'next' => $page->next]);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function sortedIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function find(ChatUserInterface $user, string $text): array
    {
        $search = $this->get(ChatMessageSearch::class);
        $uuids  = array_map(static fn ($hit): string => $hit->messageUuid, $search->search($user, $search->query($text))->hits);
        sort($uuids);

        return $uuids;
    }

    /**
     * @param list<ChatMessage> $messages
     *
     * @return list<string>
     */
    private function uuids(array $messages): array
    {
        $uuids = array_map(static fn (ChatMessage $message): string => $message->getUuid(), $messages);
        sort($uuids);

        return $uuids;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(array $input): CommandTester
    {
        $tester = new CommandTester(new ChatSearchIndexCommand($this->index()));
        $tester->execute($input);

        return $tester;
    }

    private function index(): ChatSearchIndex
    {
        return $this->get(ChatSearchIndex::class);
    }

    private function mysql(): bool
    {
        return str_starts_with((string) TestKernel::databaseUrl(), 'mysql');
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }

    private function user(string $name): TestUser
    {
        $user = new TestUser($name, $name . '@example.test');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function get(string $id): object
    {
        $service = $this->kernel->getContainer()->get($id);
        assert($service instanceof $id);

        return $service;
    }
}
