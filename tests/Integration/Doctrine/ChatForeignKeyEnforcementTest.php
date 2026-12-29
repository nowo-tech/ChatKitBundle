<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Doctrine;

use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_key_first;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function dirname;
use function file_get_contents;
use function implode;
use function in_array;
use function ltrim;
use function mb_substr;
use function parse_url;
use function preg_match;
use function preg_replace;
use function sort;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpos;
use function substr;

use const PHP_URL_PATH;

/**
 * 2.49 (MySQL 9.7 SQL-layer foreign keys): on a fresh schema, every foreign key of every bundle table refuses an
 * orphan, on insert and on update, with every nullable column of the written row NULL (MySQL 9.7.2 to 9.7.4 with
 * `innodb_native_foreign_keys=OFF`, the default, skipped the child-side check when the first index led by the
 * foreign-key column was composite and the row had NULL in a later column of it: ForeignKeyIndexOrderTest).
 *
 * The rows are written with plain SQL from the mapping alone: each NOT NULL column gets a fresh value of its type,
 * each NOT NULL foreign key a freshly inserted parent row, each nullable column NULL. In-memory SQLite (foreign keys
 * on) without CHAT_KIT_RACE_DATABASE_URL; with it, the server's throwaway database (CI job "Channel race and look-alike
 * keys": MySQL 8.4 and 9.7, MariaDB 11.4 and 11.8, PostgreSQL 17), whose schema is dropped and created per mode and
 * left in the default mode afterwards.
 */
final class ChatForeignKeyEnforcementTest extends TestCase
{
    /** A parent id no row has. */
    private const int MISSING = 2_100_000_000;

    private const string MYSQL = 'mysql';

    private const string POSTGRESQL = 'postgresql';

    private const string SQLITE = 'sqlite';

    /** The foreign keys a 2.48 schema leaves unchecked on MySQL 9.7 (`doctrine.user_reference: relation`). */
    public const array AFFECTED = [
        'nowo_chat_attachment.uploader_id',
        'nowo_chat_channel_rule.channel_id',
        'nowo_chat_message.conversation_id',
        'nowo_chat_message_mention.user_id',
    ];

    /** UPGRADING.md "To 2.49.0": the orphan check (`app_user` stands for the host's user table). */
    public const string ORPHAN_CHECK = "SELECT 'nowo_chat_message.conversation_id' AS fk, COUNT(*) AS orphans FROM nowo_chat_message x WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = x.conversation_id)"
        . " UNION ALL SELECT 'nowo_chat_channel_rule.channel_id', COUNT(*) FROM nowo_chat_channel_rule x WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = x.channel_id)"
        . " UNION ALL SELECT 'nowo_chat_attachment.uploader_id', COUNT(*) FROM nowo_chat_attachment x WHERE x.uploader_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = x.uploader_id)"
        . " UNION ALL SELECT 'nowo_chat_message_mention.user_id', COUNT(*) FROM nowo_chat_message_mention x WHERE NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = x.user_id)";

    /** The orphan check with `doctrine.user_reference: id` or `string` (user columns have no foreign key). */
    public const string ORPHAN_CHECK_REFERENCES = "SELECT 'nowo_chat_message.conversation_id' AS fk, COUNT(*) AS orphans FROM nowo_chat_message x WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = x.conversation_id)"
        . " UNION ALL SELECT 'nowo_chat_channel_rule.channel_id', COUNT(*) FROM nowo_chat_channel_rule x WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = x.channel_id)";

    /** The clean-up of the orphans, as the foreign keys' ON DELETE would have done. */
    public const array ORPHAN_CLEANUP = [
        'DELETE FROM nowo_chat_message WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = nowo_chat_message.conversation_id)',
        'DELETE FROM nowo_chat_channel_rule WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = nowo_chat_channel_rule.channel_id)',
        'UPDATE nowo_chat_attachment SET uploader_id = NULL WHERE uploader_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = nowo_chat_attachment.uploader_id)',
        'DELETE FROM nowo_chat_message_mention WHERE NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = nowo_chat_message_mention.user_id)',
    ];

    /** @var list<string> */
    public const array ORPHAN_CLEANUP_REFERENCES = [
        'DELETE FROM nowo_chat_message WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = nowo_chat_message.conversation_id)',
        'DELETE FROM nowo_chat_channel_rule WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = nowo_chat_channel_rule.channel_id)',
    ];

    /**
     * UPGRADING.md "To 2.49.0": the first index led by each foreign-key column of the chat tables, in the server's
     * order (the order in which INNODB_INDEXES lists a table's indexes, the data dictionary's, as SHOW INDEX does).
     * MySQL 8.0+ only.
     */
    public const string VERIFY_MYSQL = 'WITH ordered AS ('
        . ' SELECT TABLE_ID, NAME, ROW_NUMBER() OVER () AS position FROM information_schema.INNODB_INDEXES'
        . ' ), idx AS ('
        . ' SELECT s.TABLE_NAME, s.INDEX_NAME, MAX(IF(s.SEQ_IN_INDEX = 1, s.COLUMN_NAME, NULL)) AS lead_column,'
        . ' COUNT(*) AS columns, SUM(s.SEQ_IN_INDEX > 1 AND s.NULLABLE = \'YES\') AS nullable_later'
        . ' FROM information_schema.STATISTICS s'
        . ' WHERE s.TABLE_SCHEMA = DATABASE() AND s.INDEX_TYPE <> \'FULLTEXT\''
        . ' GROUP BY s.TABLE_NAME, s.INDEX_NAME'
        . ' ), ranked AS ('
        . ' SELECT k.TABLE_NAME, k.COLUMN_NAME, idx.INDEX_NAME, idx.columns, idx.nullable_later,'
        . ' ROW_NUMBER() OVER (PARTITION BY k.TABLE_NAME, k.COLUMN_NAME ORDER BY o.position) AS n'
        . ' FROM information_schema.KEY_COLUMN_USAGE k'
        . ' JOIN idx ON idx.TABLE_NAME = k.TABLE_NAME AND idx.lead_column = k.COLUMN_NAME'
        . ' JOIN information_schema.INNODB_TABLES it ON it.NAME = CONCAT(DATABASE(), \'/\', k.TABLE_NAME)'
        . ' JOIN ordered o ON o.TABLE_ID = it.TABLE_ID AND o.NAME = idx.INDEX_NAME'
        . ' WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL AND k.TABLE_NAME LIKE \'nowo\_chat\_%\''
        . ' )'
        . ' SELECT TABLE_NAME AS table_name, COLUMN_NAME AS fk_column, INDEX_NAME AS first_index, columns,'
        . ' IF(nullable_later = 0, \'checked\', \'NOT CHECKED\') AS on_mysql_97'
        . ' FROM ranked WHERE n = 1 ORDER BY table_name, fk_column';

    /** UPGRADING.md "To 2.49.0", MySQL / MariaDB, `doctrine.user_reference: relation`. */
    public const array UPGRADE_MYSQL = [
        'ALTER TABLE nowo_chat_message RENAME INDEX IDX_A40D82CC9AC0396 TO idx_nowo_chat_message_conv, DROP INDEX idx_nowo_chat_message_unread, DROP INDEX idx_nowo_chat_message_timeline, DROP INDEX idx_nowo_chat_message_broadcast, ADD INDEX idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at, history), ADD INDEX idx_nowo_chat_message_timeline (conversation_id, thread_root_id, sort_key, id), ADD INDEX idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, sort_key, id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_attachment RENAME INDEX IDX_A3D5E65616678C77 TO idx_nowo_chat_attachment_uploader, DROP INDEX idx_nowo_chat_attachment_drafts, DROP INDEX uniq_nowo_chat_attachment_idem, ADD INDEX idx_nowo_chat_attachment_drafts (uploader_id, state, message_id), ADD UNIQUE INDEX uniq_nowo_chat_attachment_idem (idempotency_key, uploader_id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_channel_rule DROP INDEX uniq_nowo_chat_channel_rule_user, DROP INDEX uniq_nowo_chat_channel_rule_group, ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_user (user_id, channel_id), ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_group (group_type, group_id, channel_id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_message_mention RENAME INDEX IDX_9DF33B9BA76ED395 TO idx_nowo_chat_mention_member, DROP INDEX idx_nowo_chat_mention_user, ADD INDEX idx_nowo_chat_mention_user (user_id, read_at, created_at), ALGORITHM=INPLACE, LOCK=NONE',
    ];

    /**
     * MySQL / MariaDB, `doctrine.user_reference: id` or `string`: the composites led by a user column are rebuilt after
     * its new single-column index too, so that a later switch back to `relation` gets checked foreign keys on MySQL 9.7.
     */
    public const array UPGRADE_MYSQL_REFERENCES = [
        'ALTER TABLE nowo_chat_message RENAME INDEX IDX_A40D82CC9AC0396 TO idx_nowo_chat_message_conv, DROP INDEX idx_nowo_chat_message_unread, DROP INDEX idx_nowo_chat_message_timeline, DROP INDEX idx_nowo_chat_message_broadcast, ADD INDEX idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at, history), ADD INDEX idx_nowo_chat_message_timeline (conversation_id, thread_root_id, sort_key, id), ADD INDEX idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, sort_key, id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_attachment DROP INDEX uniq_nowo_chat_attachment_idem, DROP INDEX idx_nowo_chat_attachment_drafts, ADD UNIQUE INDEX uniq_nowo_chat_attachment_idem (idempotency_key, uploader_id), ADD INDEX idx_nowo_chat_attachment_uploader (uploader_id), ADD INDEX idx_nowo_chat_attachment_drafts (uploader_id, state, message_id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_channel_rule DROP INDEX uniq_nowo_chat_channel_rule_user, DROP INDEX uniq_nowo_chat_channel_rule_group, ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_user (user_id, channel_id), ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_group (group_type, group_id, channel_id), ALGORITHM=INPLACE, LOCK=NONE',
        'ALTER TABLE nowo_chat_message_mention DROP INDEX idx_nowo_chat_mention_user, ADD INDEX idx_nowo_chat_mention_member (user_id), ADD INDEX idx_nowo_chat_mention_user (user_id, read_at, created_at), ALGORITHM=INPLACE, LOCK=NONE',
    ];

    /** PostgreSQL, `doctrine.user_reference: relation` (outside a transaction: CONCURRENTLY). */
    public const array UPGRADE_POSTGRESQL = [
        'ALTER INDEX IDX_A40D82CC9AC0396 RENAME TO idx_nowo_chat_message_conv',
        'ALTER INDEX IDX_A3D5E65616678C77 RENAME TO idx_nowo_chat_attachment_uploader',
        'ALTER INDEX IDX_9DF33B9BA76ED395 RENAME TO idx_nowo_chat_mention_member',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem_2 ON nowo_chat_attachment (idempotency_key, uploader_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem',
        'ALTER INDEX uniq_nowo_chat_attachment_idem_2 RENAME TO uniq_nowo_chat_attachment_idem',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user_2 ON nowo_chat_channel_rule (user_id, channel_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user',
        'ALTER INDEX uniq_nowo_chat_channel_rule_user_2 RENAME TO uniq_nowo_chat_channel_rule_user',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group_2 ON nowo_chat_channel_rule (group_type, group_id, channel_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group',
        'ALTER INDEX uniq_nowo_chat_channel_rule_group_2 RENAME TO uniq_nowo_chat_channel_rule_group',
    ];

    /** PostgreSQL, `doctrine.user_reference: id` or `string`. */
    public const array UPGRADE_POSTGRESQL_REFERENCES = [
        'ALTER INDEX IDX_A40D82CC9AC0396 RENAME TO idx_nowo_chat_message_conv',
        'CREATE INDEX CONCURRENTLY idx_nowo_chat_attachment_uploader ON nowo_chat_attachment (uploader_id)',
        'CREATE INDEX CONCURRENTLY idx_nowo_chat_mention_member ON nowo_chat_message_mention (user_id)',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem_2 ON nowo_chat_attachment (idempotency_key, uploader_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem',
        'ALTER INDEX uniq_nowo_chat_attachment_idem_2 RENAME TO uniq_nowo_chat_attachment_idem',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user_2 ON nowo_chat_channel_rule (user_id, channel_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user',
        'ALTER INDEX uniq_nowo_chat_channel_rule_user_2 RENAME TO uniq_nowo_chat_channel_rule_user',
        'CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group_2 ON nowo_chat_channel_rule (group_type, group_id, channel_id)',
        'DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group',
        'ALTER INDEX uniq_nowo_chat_channel_rule_group_2 RENAME TO uniq_nowo_chat_channel_rule_group',
    ];

    /** SQLite, `doctrine.user_reference: relation`. */
    public const array UPGRADE_SQLITE = [
        'DROP INDEX IDX_A40D82CC9AC0396',
        'CREATE INDEX idx_nowo_chat_message_conv ON nowo_chat_message (conversation_id)',
        'DROP INDEX IDX_A3D5E65616678C77',
        'CREATE INDEX idx_nowo_chat_attachment_uploader ON nowo_chat_attachment (uploader_id)',
        'DROP INDEX IDX_9DF33B9BA76ED395',
        'CREATE INDEX idx_nowo_chat_mention_member ON nowo_chat_message_mention (user_id)',
        'DROP INDEX uniq_nowo_chat_attachment_idem',
        'CREATE UNIQUE INDEX uniq_nowo_chat_attachment_idem ON nowo_chat_attachment (idempotency_key, uploader_id)',
        'DROP INDEX uniq_nowo_chat_channel_rule_user',
        'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_user ON nowo_chat_channel_rule (user_id, channel_id)',
        'DROP INDEX uniq_nowo_chat_channel_rule_group',
        'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (group_type, group_id, channel_id)',
    ];

    /** SQLite, `doctrine.user_reference: id` or `string`. */
    public const array UPGRADE_SQLITE_REFERENCES = [
        'DROP INDEX IDX_A40D82CC9AC0396',
        'CREATE INDEX idx_nowo_chat_message_conv ON nowo_chat_message (conversation_id)',
        'CREATE INDEX idx_nowo_chat_attachment_uploader ON nowo_chat_attachment (uploader_id)',
        'CREATE INDEX idx_nowo_chat_mention_member ON nowo_chat_message_mention (user_id)',
        'DROP INDEX uniq_nowo_chat_attachment_idem',
        'CREATE UNIQUE INDEX uniq_nowo_chat_attachment_idem ON nowo_chat_attachment (idempotency_key, uploader_id)',
        'DROP INDEX uniq_nowo_chat_channel_rule_user',
        'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_user ON nowo_chat_channel_rule (user_id, channel_id)',
        'DROP INDEX uniq_nowo_chat_channel_rule_group',
        'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (group_type, group_id, channel_id)',
    ];

    private TestKernel $kernel;

    private EntityManagerInterface $em;

    private int $sequence = 0;

    /** @var array<string, ClassMetadata<object>> table => root entity metadata */
    private array $tables = [];

    protected function setUp(): void
    {
        $url = TestKernel::databaseUrl();
        if ($url === null) {
            return;
        }
        $database = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        if (preg_match('/(?:^|_)(?:test|race|throwaway)(?:_|$)/', $database) !== 1) {
            throw new RuntimeException(sprintf('Refusing to use database "%s": the setup drops everything in it.', $database));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        if (TestKernel::databaseUrl() === null) {
            return;
        }
        $kernel = new TestKernel();
        $kernel->boot();

        try {
            $em = $kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
            assert($em instanceof EntityManagerInterface);
            $tool = new SchemaTool($em);
            $tool->dropDatabase();
            $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield ChatUserReferences::RELATION => [ChatUserReferences::RELATION];
        yield ChatUserReferences::ID => [ChatUserReferences::ID];
        yield ChatUserReferences::STRING => [ChatUserReferences::STRING];
    }

    #[DataProvider('modes')]
    public function testEveryForeignKeyRefusesAnOrphan(string $mode): void
    {
        $this->boot($mode);

        $checked = [];
        self::assertSame([], $this->orphansAccepted($checked), 'orphans accepted on ' . $this->connection()->getDatabasePlatform()::class);
        foreach (['nowo_chat_channel_rule.channel_id', 'nowo_chat_message.conversation_id', 'nowo_chat_attachment.message_id'] as $key) {
            self::assertContains($key, $checked);
        }
        if ($mode === ChatUserReferences::RELATION) {
            foreach (['nowo_chat_attachment.uploader_id', 'nowo_chat_message_mention.user_id', 'nowo_chat_channel_rule.user_id'] as $key) {
                self::assertContains($key, $checked);
            }
        }
    }

    /**
     * A 2.48 schema (rebuilt from the 2.49 one, index order included) is brought to 2.49 by the UPGRADING.md "To
     * 2.49.0" statements of its platform: the orphan check finds what a MySQL 9.7 server let in, the clean-up removes
     * it, then every foreign key holds and the schema diff is empty.
     */
    #[DataProvider('modes')]
    public function testTheUpgradingStatementsFixAnExistingSchema(string $mode): void
    {
        $this->boot($mode);
        $connection = $this->connection();
        $platform   = $connection->getDatabasePlatform();
        $relation   = $mode === ChatUserReferences::RELATION;
        foreach (self::downgrade($platform, $relation) as $statement) {
            $connection->executeStatement($statement);
        }
        $tool     = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        self::assertNotSame([], $tool->getUpdateSchemaSql($metadata), 'the 2.48 schema differs');

        $checked  = [];
        $accepted = $this->orphansAccepted($checked);
        $expected = $relation ? self::AFFECTED : ['nowo_chat_channel_rule.channel_id', 'nowo_chat_message.conversation_id'];
        if (self::nativeForeignKeysOff($connection)) {
            $affected = [];
            foreach ($accepted as $write) {
                $affected[] = substr($write, 0, (int) strpos($write, ' '));
            }
            self::assertSame($expected, array_values(array_unique($affected)), 'the 2.48 schema skips these checks');
        } else {
            self::assertSame([], $accepted);
        }

        self::assertSame(self::mysqlServer($connection) ? $expected : [], self::notChecked($connection), 'the verification query finds them');

        $check   = str_replace('app_user', 'test_user', $relation ? self::ORPHAN_CHECK : self::ORPHAN_CHECK_REFERENCES);
        $orphans = 0;
        foreach ($connection->fetchAllAssociative($check) as $row) {
            $orphans += (int) $row['orphans'];
        }
        self::assertSame($accepted === [] ? 0 : count($accepted), $orphans);
        foreach ($relation ? self::ORPHAN_CLEANUP : self::ORPHAN_CLEANUP_REFERENCES as $statement) {
            $connection->executeStatement(str_replace('app_user', 'test_user', $statement));
        }
        foreach ($connection->fetchAllAssociative($check) as $row) {
            self::assertSame(0, (int) $row['orphans'], (string) $row['fk']);
        }

        foreach (self::upgrade($platform, $relation) as $statement) {
            $connection->executeStatement($statement);
        }
        self::assertSame([], $tool->getUpdateSchemaSql($metadata), 'the UPGRADING.md statements give the 2.49 schema');
        self::assertSame([], self::notChecked($connection));
        self::assertSame([], $this->orphansAccepted($checked));
    }

    /**
     * A 2.48 schema in `id` mode, brought to 2.49 by the UPGRADING.md "To 2.49.0" id / string statements, then switched
     * back to `relation` with the generated Doctrine diff (UPGRADING.md "Back to `relation`"): the foreign keys the
     * diff adds are checked, MySQL 9.7 included (the first index led by each user column is the single-column one).
     * PostgreSQL and SQLite check foreign keys whatever the index order, and the generated diff needs a hand-written
     * `USING` cast on PostgreSQL: the switch runs on MySQL and MariaDB.
     */
    public function testSwitchingBackToRelationAfterTheUpgradeKeepsTheChecks(): void
    {
        $this->boot(ChatUserReferences::ID);
        $connection = $this->connection();
        $platform   = $connection->getDatabasePlatform();
        $checked    = [];
        if (!$platform instanceof AbstractMySQLPlatform) {
            self::assertSame([], $this->orphansAccepted($checked));

            return;
        }
        foreach ([...self::downgrade($platform, false), ...self::upgrade($platform, false)] as $statement) {
            $connection->executeStatement($statement);
        }
        $tool = new SchemaTool($this->em);
        self::assertSame([], $tool->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()), 'the id / string statements give the 2.49 schema');

        $this->boot(ChatUserReferences::RELATION, false);
        $tool     = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $diff     = $tool->getUpdateSchemaSql($metadata);
        self::assertNotSame([], $diff, 'the switch to relation has a diff');
        foreach ($diff as $statement) {
            $this->connection()->executeStatement($statement);
        }
        self::assertSame([], $tool->getUpdateSchemaSql($metadata), 'the diff gives the relation schema');
        self::assertSame([], self::notChecked($this->connection()));

        self::assertSame([], $this->orphansAccepted($checked), 'orphans accepted after the switch on ' . $platform::class);
        foreach (['nowo_chat_attachment.uploader_id', 'nowo_chat_message_mention.user_id'] as $key) {
            self::assertContains($key, $checked);
        }
    }

    /**
     * Every statement of the tests is in UPGRADING.md "To 2.49.0" (whitespace aside).
     */
    public function testTheUpgradingGuideHasTheStatements(): void
    {
        $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');
        $start = strpos($guide, "\n## To 2.49.0");
        self::assertNotFalse($start);
        $end     = strpos($guide, "\n## To ", $start + 1);
        $section = (string) preg_replace('/\s+/', ' ', substr($guide, $start, $end === false ? null : $end - $start));
        $all     = [...self::ORPHAN_CLEANUP, ...self::ORPHAN_CLEANUP_REFERENCES, self::ORPHAN_CHECK, self::ORPHAN_CHECK_REFERENCES, self::VERIFY_MYSQL];
        foreach ([true, false] as $relation) {
            foreach ([self::MYSQL, self::POSTGRESQL, self::SQLITE] as $platform) {
                $all = [...$all, ...self::statements($platform, $relation)];
            }
        }
        foreach ($all as $statement) {
            self::assertStringContainsString((string) preg_replace('/\s+/', ' ', $statement) . ';', $section);
        }
    }

    /**
     * The orphan writes the server accepts (`table.column (insert|update)`), one insert and one update per foreign key
     * of the bundle tables; `$checked` gets the foreign keys.
     *
     * @param list<string> $checked
     *
     * @return list<string>
     */
    private function orphansAccepted(array &$checked): array
    {
        $accepted = [];
        $checked  = [];
        foreach ($this->tables as $table => $metadata) {
            if (!str_starts_with($metadata->getName(), 'Nowo\\ChatKitBundle\\Entity\\')) {
                continue;
            }
            foreach ($this->foreignKeys($metadata) as $column => $parent) {
                $checked[] = $table . '.' . $column;
                $missing   = $this->missingValue($parent['table'], $parent['column']);

                try {
                    $this->insertRow($table, [$column => $missing]);
                    $accepted[] = $table . '.' . $column . ' (insert)';
                } catch (ForeignKeyConstraintViolationException) {
                }

                $row   = $this->insertRow($table);
                $where = [];
                foreach ($metadata->getIdentifierColumnNames() as $id) {
                    $where[$id] = $row[$id];
                }

                try {
                    $this->connection()->update($table, [$column => $missing], $where);
                    $accepted[] = $table . '.' . $column . ' (update)';
                } catch (ForeignKeyConstraintViolationException) {
                }
            }
        }
        self::assertNotSame([], $checked);
        sort($accepted);

        return $accepted;
    }

    /** MySQL 9.7+ checking foreign keys in the SQL layer (`innodb_native_foreign_keys` OFF). */
    private static function nativeForeignKeysOff(Connection $connection): bool
    {
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return false;
        }
        $row = $connection->fetchAssociative("SHOW GLOBAL VARIABLES LIKE 'innodb_native_foreign_keys'");

        return $row !== false && in_array((string) ($row['Value'] ?? $row['VALUE'] ?? ''), ['0', 'OFF'], true);
    }

    /** MySQL itself (not MariaDB, whose information_schema has no INNODB_TABLES and which checks foreign keys in InnoDB). */
    private static function mysqlServer(Connection $connection): bool
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            && !str_contains((string) $connection->fetchOne('SELECT VERSION()'), 'MariaDB');
    }

    /**
     * The foreign keys (`table.column`) the UPGRADING.md verification query reports as not checked on MySQL 9.7 (none
     * off MySQL).
     *
     * @return list<string>
     */
    private static function notChecked(Connection $connection): array
    {
        if (!self::mysqlServer($connection)) {
            return [];
        }
        $keys = [];
        foreach ($connection->fetchAllAssociative(self::VERIFY_MYSQL) as $row) {
            if ($row['on_mysql_97'] === 'NOT CHECKED') {
                $keys[] = $row['table_name'] . '.' . $row['fk_column'];
            }
        }

        return $keys;
    }

    private static function family(AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform => self::MYSQL,
            $platform instanceof PostgreSQLPlatform    => self::POSTGRESQL,
            $platform instanceof SQLitePlatform        => self::SQLITE,
            default                                    => self::fail('No statements for ' . $platform::class),
        };
    }

    /**
     * The UPGRADING.md "To 2.49.0" statements of a platform family (`$relation`: `doctrine.user_reference: relation`).
     *
     * @return list<string>
     */
    private static function upgrade(AbstractPlatform $platform, bool $relation): array
    {
        return self::statements(self::family($platform), $relation);
    }

    /**
     * @return list<string>
     */
    private static function statements(string $family, bool $relation): array
    {
        return match ($family) {
            self::MYSQL      => $relation ? self::UPGRADE_MYSQL : self::UPGRADE_MYSQL_REFERENCES,
            self::POSTGRESQL => $relation ? self::UPGRADE_POSTGRESQL : self::UPGRADE_POSTGRESQL_REFERENCES,
            default          => $relation ? self::UPGRADE_SQLITE : self::UPGRADE_SQLITE_REFERENCES,
        };
    }

    /**
     * Turns the 2.49 schema back into the 2.48 one: the 2.48 unique keys, and the foreign-key indexes the schema tool
     * created (MySQL puts an index created later after the existing ones, as in a 2.48 `CREATE TABLE`).
     *
     * @return list<string>
     */
    private static function downgrade(AbstractPlatform $platform, bool $relation): array
    {
        $mysql = $platform instanceof AbstractMySQLPlatform;
        $drop  = static fn (string $index, string $table): string => $mysql ? sprintf('DROP INDEX %s ON %s', $index, $table) : 'DROP INDEX ' . $index;

        $statements = [
            $drop('idx_nowo_chat_message_conv', 'nowo_chat_message'),
            'CREATE INDEX IDX_A40D82CC9AC0396 ON nowo_chat_message (conversation_id)',
            $drop('idx_nowo_chat_attachment_uploader', 'nowo_chat_attachment'),
            $drop('uniq_nowo_chat_attachment_idem', 'nowo_chat_attachment'),
            'CREATE UNIQUE INDEX uniq_nowo_chat_attachment_idem ON nowo_chat_attachment (uploader_id, idempotency_key)',
            $drop('uniq_nowo_chat_channel_rule_user', 'nowo_chat_channel_rule'),
            'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_user ON nowo_chat_channel_rule (channel_id, user_id)',
            $drop('uniq_nowo_chat_channel_rule_group', 'nowo_chat_channel_rule'),
            'CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (channel_id, group_type, group_id)',
            $drop('idx_nowo_chat_mention_member', 'nowo_chat_message_mention'),
        ];
        if ($relation) {
            $statements[] = 'CREATE INDEX IDX_A3D5E65616678C77 ON nowo_chat_attachment (uploader_id)';
            $statements[] = 'CREATE INDEX IDX_9DF33B9BA76ED395 ON nowo_chat_message_mention (user_id)';
        }

        return $statements;
    }

    /**
     * Boots the kernel of a mode; `$fresh`: on a new schema (otherwise the schema of the database stays as it is).
     */
    private function boot(string $mode, bool $fresh = true): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        $this->tables = [];
        $this->kernel = new TestKernel(['profiles' => ['default' => ($mode === ChatUserReferences::STRING ? ['user_class' => null] : []) + ['doctrine' => ['user_reference' => $mode]]]]);
        $this->kernel->boot();
        $em = $this->kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        if ($fresh) {
            $tool = new SchemaTool($em);
            $tool->dropDatabase();
            $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
            self::assertSame([], $tool->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'no drift right after createSchema()');
        }
        if ($this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->connection()->executeStatement('PRAGMA foreign_keys = ON');
        }
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            assert($metadata instanceof ClassMetadata);
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || $metadata->getName() !== $metadata->rootEntityName) {
                continue;
            }
            $this->tables[$metadata->getTableName()] = $metadata;
        }
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }

    /**
     * The single-column foreign keys of the table: local column => referenced table and column, nullability.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return array<string, array{table: string, column: string, nullable: bool}>
     */
    private function foreignKeys(ClassMetadata $metadata): array
    {
        $keys = [];
        foreach ($metadata->associationMappings as $association) {
            if (!$association->isToOneOwningSide()) {
                continue;
            }
            $target = $this->em->getClassMetadata($association->targetEntity);
            foreach ($association->joinColumns as $joinColumn) {
                $keys[$joinColumn->name] = ['table' => $target->getTableName(), 'column' => $joinColumn->referencedColumnName, 'nullable' => $joinColumn->nullable ?? true];
            }
        }

        return $keys;
    }

    /**
     * Inserts a row with fresh values (and fresh parent rows) and returns the written values.
     *
     * @param array<string, mixed> $given column => value
     *
     * @return array<string, mixed>
     */
    private function insertRow(string $table, array $given = [], int $depth = 0): array
    {
        self::assertLessThan(8, $depth, 'a NOT NULL foreign-key cycle at ' . $table);
        $metadata = $this->tables[$table] ?? self::fail('No root entity for table ' . $table);
        $values   = [];
        $types    = [];
        foreach ($metadata->fieldMappings as $field) {
            $column = $field->columnName;
            if ($field->nullable === true && !isset($field->id)) {
                continue;
            }
            $types[$column]  = $field->type;
            $values[$column] = $this->freshValue($field->type, $field->length);
        }
        if ($metadata->discriminatorColumn !== null) {
            $values[$metadata->discriminatorColumn->name] = (string) array_key_first($metadata->discriminatorMap);
        }
        foreach ($this->foreignKeys($metadata) as $column => $parent) {
            if ($parent['nullable'] || isset($given[$column])) {
                continue;
            }
            $values[$column] = $this->insertRow($parent['table'], [], $depth + 1)[$parent['column']];
        }
        foreach ($given as $column => $value) {
            $values[$column] = $value;
            unset($types[$column]);
        }
        $this->connection()->insert($table, $values, $types);

        return $values;
    }

    private function freshValue(string $type, ?int $length): mixed
    {
        $n = ++$this->sequence;

        return match (true) {
            in_array($type, ['integer', 'smallint', 'bigint'], true)          => 1_000 + $n,
            $type === 'boolean'                                               => false,
            $type === 'guid'                                                  => sprintf('00000000-0000-4000-8000-%012d', $n),
            in_array($type, ['string', 'text', 'ascii_string'], true)         => mb_substr('v' . $n, 0, $length ?? 255),
            in_array($type, ['json', 'simple_array'], true)                   => [],
            in_array($type, ['decimal', 'float'], true)                       => '1',
            in_array($type, ['blob', 'binary'], true)                         => 'x',
            str_ends_with($type, '_immutable')                                => new DateTimeImmutable('2026-01-01 00:00:00'),
            in_array($type, ['datetime', 'datetimetz', 'date', 'time'], true) => new DateTime('2026-01-01 00:00:00'),
            default                                                           => self::fail('No fresh value for type ' . $type),
        };
    }

    private function missingValue(string $table, string $column): int|string
    {
        $metadata = $this->tables[$table] ?? self::fail('No root entity for table ' . $table);
        $type     = $metadata->getTypeOfField($metadata->getFieldForColumn($column));

        return in_array($type, ['integer', 'smallint', 'bigint'], true) ? self::MISSING : 'missing-' . implode('', [$table, $column]);
    }
}
