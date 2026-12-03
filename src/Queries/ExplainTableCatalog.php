<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Read-only catalog lookups for {@see QueryExplainAnalyzer}: the estimated row count of a table and the column
 * lists of its existing indexes.
 *
 * Each answer is kept once for each connection and table in this process (one `perf:pages` or `perf:requests`
 * run), at most {@see MAX_ENTRIES} entries, so a sweep asks the catalog once for each table.
 *
 * SAFETY INVARIANT: only catalog `SELECT` statements (PostgreSQL `pg_class`, Laravel's schema `getIndexes()`); a
 * failed lookup gives "unknown", never an error.
 */
final class ExplainTableCatalog
{
    private const int MAX_ENTRIES = 256;

    /** @var array<string, int|null> */
    private static array $rows = [];

    /** @var array<string, list<list<string>>> */
    private static array $indexes = [];

    public static function flush(): void
    {
        self::$rows = [];
        self::$indexes = [];
    }

    /**
     * The planner's row estimate for the whole table, or null when the driver gives none or the table was never
     * analyzed. Only PostgreSQL is asked (`pg_class.reltuples`); MySQL gives the estimate in its `EXPLAIN` rows.
     */
    public static function estimatedRows(ConnectionInterface $connection, string $driver, string $table): ?int
    {
        if ($driver !== 'pgsql') {
            return null;
        }

        $key = self::key($connection, $table);

        if (array_key_exists($key, self::$rows)) {
            return self::$rows[$key];
        }

        $estimate = null;

        try {
            $row = $connection->selectOne('select reltuples::bigint as estimate from pg_class where oid = to_regclass(?)', [$table]);
            $value = is_object($row) ? ($row->estimate ?? null) : null;

            // reltuples is -1 for a table that was never vacuumed or analyzed (PostgreSQL 14+).
            if (is_numeric($value) && (int) $value >= 0) {
                $estimate = (int) $value;
            }
        } catch (Throwable) {
            $estimate = null;
        }

        if (count(self::$rows) >= self::MAX_ENTRIES) {
            self::$rows = [];
        }

        return self::$rows[$key] = $estimate;
    }

    /**
     * The column list of each existing index of `$table` (primary key and unique indexes too), in index order.
     *
     * @return list<list<string>>
     */
    public static function indexColumns(ConnectionInterface $connection, string $table): array
    {
        $key = self::key($connection, $table);

        if (isset(self::$indexes[$key])) {
            return self::$indexes[$key];
        }

        $lists = [];

        try {
            if ($connection instanceof Connection) {
                $prefix = $connection->getTablePrefix();
                $unprefixed = $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;

                foreach ($connection->getSchemaBuilder()->getIndexes($unprefixed) as $index) {
                    $columns = array_values(array_filter($index['columns'], is_string(...)));

                    if ($columns !== []) {
                        $lists[] = $columns;
                    }
                }
            }
        } catch (Throwable) {
            $lists = [];
        }

        if (count(self::$indexes) >= self::MAX_ENTRIES) {
            self::$indexes = [];
        }

        return self::$indexes[$key] = $lists;
    }

    private static function key(ConnectionInterface $connection, string $table): string
    {
        $name = $connection instanceof Connection ? $connection->getName() : null;

        return ($name ?? 'connection-'.spl_object_id($connection)).'|'.$table;
    }
}
