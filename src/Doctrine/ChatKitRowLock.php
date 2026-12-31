<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;

use function array_chunk;
use function array_unique;
use function array_values;
use function sort;

/**
 * 1.30 (Beacon spec 239): a single-row read that locks the row until the transaction ends.
 *
 * - exclusive: `FOR UPDATE`; on PostgreSQL `FOR NO KEY UPDATE`, which still serialises the writers of the row but lets
 *   the foreign-key checks of inserted children (`FOR KEY SHARE`) through (audit QD-I3);
 * - shared: `FOR SHARE` (MySQL 8, PostgreSQL), `LOCK IN SHARE MODE` (MariaDB): readers of the row do not wait for each
 *   other, but wait for (and hold off) an exclusive lock.
 *
 * SQLite has no row locks (a writing transaction locks the whole database): the plain read runs. Other platforms take
 * DBAL's `FOR UPDATE` for both, or the plain read when they have none.
 *
 * @internal
 */
final class ChatKitRowLock
{
    /** Rows per statement of ids(). */
    private const int CHUNK = 500;

    /**
     * @param Connection $connection The connection of the query
     * @param QueryBuilder $query A DBAL query selecting one value
     * @param bool $shared A shared lock instead of an exclusive one
     *
     * @return mixed The first column of the first row; false when there is none
     */
    public static function fetchOne(Connection $connection, QueryBuilder $query, bool $shared = false): mixed
    {
        $platform = $connection->getDatabasePlatform();
        $clause   = match (true) {
            $platform instanceof PostgreSQLPlatform    => $shared ? 'FOR SHARE' : 'FOR NO KEY UPDATE',
            $platform instanceof MariaDBPlatform       => $shared ? 'LOCK IN SHARE MODE' : 'FOR UPDATE',
            $platform instanceof AbstractMySQLPlatform => $shared ? 'FOR SHARE' : 'FOR UPDATE',
            default                                    => null,
        };
        if ($clause !== null) {
            return $connection->fetchOne($query->getSQL() . ' ' . $clause, $query->getParameters(), $query->getParameterTypes());
        }
        $locked = (clone $query)->forUpdate();
        try {
            $locked->getSQL();
        } catch (DbalException) {
            // Not supported by the platform (DBAL 4: NotSupported; DBAL 3: a plain DBAL exception).
            return $query->fetchOne();
        }

        return $locked->fetchOne();
    }

    /**
     * 2.51: the first column of every row, each one locked exclusively (the clause fetchOne() uses), in the query's order.
     *
     * @param Connection $connection The connection of the query
     * @param QueryBuilder $query A DBAL query on one table, ordered by its primary key
     *
     * @return list<mixed> The first column of the locked rows
     */
    public static function fetchFirstColumn(Connection $connection, QueryBuilder $query): array
    {
        $platform = $connection->getDatabasePlatform();
        $clause   = match (true) {
            $platform instanceof PostgreSQLPlatform    => ' FOR NO KEY UPDATE',
            $platform instanceof AbstractMySQLPlatform => ' FOR UPDATE',
            default                                    => '',
        };

        return $connection->fetchFirstColumn($query->getSQL() . $clause, $query->getParameters(), $query->getParameterTypes());
    }

    /**
     * 2.51: locks the rows of these ids until the end of the caller's transaction, in id order (one order for every unit
     * of work that locks several rows of a table).
     *
     * MySQL and MariaDB are told to go by the primary key: for a long list the optimizer may read the whole table
     * instead, and a locking read locks every row it reads, so writers of unrelated rows would wait. `uuid` is read for the
     * same reason: with the id alone the primary key covers the query, and MySQL may walk all of it.
     *
     * @param string $table The table (with the columns `id` and `uuid`)
     * @param list<int> $ids Row ids
     *
     * @return list<int> The ids whose row exists (and is now locked)
     */
    public static function ids(Connection $connection, string $table, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $hint   = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FORCE INDEX (PRIMARY)' : '';
        $locked = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (self::fetchFirstColumn($connection, $connection->createQueryBuilder()->select('id', 'uuid')->from($table . $hint)
                ->where('id IN (:ids)')->orderBy('id', 'ASC')->setParameter('ids', $chunk, ArrayParameterType::INTEGER)) as $id) {
                $locked[] = (int) $id;
            }
        }

        return $locked;
    }
}
