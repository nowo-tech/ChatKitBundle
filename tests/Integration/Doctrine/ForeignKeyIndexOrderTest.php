<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_merge;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function sort;
use function sprintf;

/**
 * 2.49 (MySQL 9.7 SQL-layer foreign keys, `innodb_native_foreign_keys=OFF` by default): MySQL 9.7 skips the
 * child-side check of a foreign key, accepting an orphan, when the first index of the table led by the foreign-key
 * column is composite and the written row has NULL in one of its later columns. MySQL orders a table's indexes as
 * PRIMARY, the UNIQUE indexes with only NOT NULL columns, the other UNIQUE indexes, then the plain indexes in creation
 * order (the order of the generated `CREATE TABLE`; the schema tool adds an implicit index for a foreign key no
 * index leads with, after the mapped ones).
 *
 * For every foreign key of the bundle's schema, in every `doctrine.user_reference` mode, the first index (in that
 * order) led by its column is a single-column index or has NOT NULL later columns only. The behaviour on the servers
 * is ChatForeignKeyEnforcementTest.
 */
final class ForeignKeyIndexOrderTest extends TestCase
{
    private TestKernel $kernel;

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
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
    public function testTheFirstIndexOfEveryForeignKeyNeverSkipsTheCheck(string $mode): void
    {
        $checked  = [];
        $failures = [];
        foreach ($this->metadata($mode) as $metadata) {
            $nullable = self::nullableColumns($metadata);
            foreach (self::foreignKeyColumns($metadata) as $column) {
                $index     = self::firstIndexLedBy($metadata, $column);
                $later     = array_slice($index['columns'], 1);
                $null      = array_values(array_filter($later, static fn (string $c): bool => in_array($c, $nullable, true)));
                $key       = $metadata->getTableName() . '.' . $column;
                $checked[] = $key;
                if ($null !== []) {
                    $failures[] = sprintf('%s: first index %s (%s), nullable %s', $key, $index['name'], implode(', ', $index['columns']), implode(', ', $null));
                }
            }
        }

        self::assertNotSame([], $checked);
        self::assertSame([], $failures);
        if ($mode === ChatUserReferences::RELATION) {
            foreach (['nowo_chat_attachment.uploader_id', 'nowo_chat_channel_rule.channel_id', 'nowo_chat_message_mention.user_id', 'nowo_chat_attachment.message_id'] as $key) {
                self::assertContains($key, $checked);
            }
        }
    }

    /**
     * The index order rules the test relies on.
     */
    public function testTheOrderPutsUniqueIndexesFirst(): void
    {
        $metadata = $this->classMetadata(ChatUserReferences::RELATION, 'nowo_chat_channel_rule');

        $names = [];
        foreach (self::orderedIndexes($metadata) as $index) {
            $names[] = $index['name'] . ' (' . implode(', ', $index['columns']) . ')';
        }
        self::assertSame([
            'primary (id)',
            'uniq_nowo_chat_channel_rule_uuid (uuid)',
            'uniq_nowo_chat_channel_rule_user (user_id, channel_id)',
            'uniq_nowo_chat_channel_rule_group (group_type, group_id, channel_id)',
            'idx_nowo_chat_channel_rule_member (user_id)',
            'idx_nowo_chat_channel_rule_group (group_type, group_id)',
            'implicit_added_by_id (added_by_id)',
            'implicit_channel_id (channel_id)',
        ], $names);
        self::assertSame(['name' => 'implicit_channel_id', 'columns' => ['channel_id']], self::firstIndexLedBy($metadata, 'channel_id'));
        self::assertSame('uniq_nowo_chat_channel_rule_user', self::firstIndexLedBy($metadata, 'user_id')['name']);

        $mention = $this->classMetadata(ChatUserReferences::RELATION, 'nowo_chat_message_mention');
        self::assertSame(['name' => 'idx_nowo_chat_mention_member', 'columns' => ['user_id']], self::firstIndexLedBy($mention, 'user_id'));
    }

    /**
     * @return list<ClassMetadata<object>>
     */
    private function metadata(string $mode): array
    {
        $this->kernel = new TestKernel(['profiles' => ['default' => ($mode === ChatUserReferences::STRING ? ['user_class' => null] : []) + ['doctrine' => ['user_reference' => $mode]]]]);
        $this->kernel->boot();
        $em = $this->kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($em instanceof EntityManagerInterface);
        $all = [];
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            assert($metadata instanceof ClassMetadata);
            if (!$metadata->isMappedSuperclass && !$metadata->isEmbeddedClass) {
                $all[] = $metadata;
            }
        }

        return $all;
    }

    /**
     * @return ClassMetadata<object>
     */
    private function classMetadata(string $mode, string $table): ClassMetadata
    {
        foreach ($this->metadata($mode) as $metadata) {
            if ($metadata->getTableName() === $table) {
                return $metadata;
            }
        }
        self::fail('No table ' . $table);
    }

    /**
     * The single-column foreign keys of the table (local column names).
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    public static function foreignKeyColumns(ClassMetadata $metadata): array
    {
        $columns = [];
        foreach ($metadata->associationMappings as $association) {
            if (!$association->isToOneOwningSide()) {
                continue;
            }
            foreach ($association->joinColumns as $joinColumn) {
                $columns[] = $joinColumn->name;
            }
        }
        sort($columns);

        return $columns;
    }

    /**
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    public static function nullableColumns(ClassMetadata $metadata): array
    {
        $columns = [];
        foreach ($metadata->fieldMappings as $field) {
            if ($field->nullable === true) {
                $columns[] = $field->columnName;
            }
        }
        foreach ($metadata->associationMappings as $association) {
            if (!$association->isToOneOwningSide()) {
                continue;
            }
            foreach ($association->joinColumns as $joinColumn) {
                if ($joinColumn->nullable ?? true) {
                    $columns[] = $joinColumn->name;
                }
            }
        }

        return $columns;
    }

    /**
     * @param ClassMetadata<object> $metadata
     *
     * @return array{name: string, columns: list<string>}
     */
    public static function firstIndexLedBy(ClassMetadata $metadata, string $column): array
    {
        foreach (self::orderedIndexes($metadata) as $index) {
            if ($index['columns'][0] === $column) {
                return $index;
            }
        }

        self::fail('No index led by ' . $metadata->getTableName() . '.' . $column);
    }

    /**
     * The table's indexes in MySQL's order: PRIMARY, the UNIQUE indexes with NOT NULL columns only, the other UNIQUE
     * indexes, the plain indexes in creation order, then the implicit foreign-key indexes (full-text ones left out).
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return list<array{name: string, columns: list<string>}>
     */
    public static function orderedIndexes(ClassMetadata $metadata): array
    {
        $nullable = self::nullableColumns($metadata);
        $strict   = [];
        $loose    = [];
        $plain    = [];
        $primary  = [];
        foreach ($metadata->getIdentifierFieldNames() as $field) {
            $primary[] = $metadata->getColumnName($field);
        }
        foreach ($metadata->fieldMappings as $field) {
            if ($field->unique === true) {
                $strict[] = ['name' => 'unique_' . $field->columnName, 'columns' => [$field->columnName]];
            }
        }
        foreach ($metadata->table['uniqueConstraints'] ?? [] as $name => $unique) {
            $columns = self::columns($metadata, $unique);
            $index   = ['name' => (string) $name, 'columns' => $columns];
            if (array_filter($columns, static fn (string $c): bool => in_array($c, $nullable, true)) === []) {
                $strict[] = $index;
            } else {
                $loose[] = $index;
            }
        }
        foreach ($metadata->table['indexes'] ?? [] as $name => $index) {
            if (in_array('fulltext', $index['flags'] ?? [], true)) {
                continue;
            }
            $plain[] = ['name' => (string) $name, 'columns' => self::columns($metadata, $index)];
        }
        $indexes = array_merge([['name' => 'primary', 'columns' => $primary]], $strict, $loose, $plain);
        // The schema tool's implicit index of a foreign key (doctrine/dbal: unless an index has exactly its column).
        foreach (self::foreignKeyColumns($metadata) as $column) {
            $fulfilled = false;
            foreach ($indexes as $index) {
                $fulfilled = $fulfilled || $index['columns'] === [$column];
            }
            if (!$fulfilled) {
                $indexes[] = ['name' => 'implicit_' . $column, 'columns' => [$column]];
            }
        }

        return $indexes;
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param array{columns?: list<string>, fields?: list<string>, ...} $index
     *
     * @return list<string>
     */
    private static function columns(ClassMetadata $metadata, array $index): array
    {
        if (isset($index['columns'])) {
            return array_values($index['columns']);
        }
        $columns = [];
        foreach ($index['fields'] ?? [] as $field) {
            $columns[] = $metadata->getColumnName($field);
        }
        self::assertGreaterThan(0, count($columns));

        return $columns;
    }
}
