<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Queries;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Olgun\PagePerformance\QueryDigest;
use Throwable;

/**
 * Read-only SQL `EXPLAIN` analyzer detecting full table scans, filesorts,
 * temporary tables, and suggesting missing indexes across SQLite, MySQL, and
 * PostgreSQL.
 *
 * Pattern: **Strategy** per SQL driver (`sqlite`, `mysql`/`mariadb`, `pgsql`).
 *
 * SAFETY INVARIANT: strictly read-only — only pure single-statement `SELECT`
 * queries are explained; writes, DDL, locking clauses, and multi-statements
 * are always refused.
 */
final readonly class QueryExplainAnalyzer
{
    /**
     * Determine whether `$sql` is a pure read-only `SELECT` safe for `EXPLAIN`.
     */
    public static function isSafeToExplain(string $sql): bool
    {
        $trimmed = ltrim($sql);

        if ($trimmed === '' || preg_match('/^select\b/i', $trimmed) !== 1) {
            return false;
        }

        // Refuse multi-statements, write clauses, and lock/export modifiers.
        if (str_contains(rtrim($trimmed, " \t\n\r;"), ';')) {
            return false;
        }

        return preg_match('/\b(into\s+outfile|into\s+dumpfile|for\s+update|lock\s+in\s+share\s+mode)\b/i', $trimmed) !== 1;
    }

    /**
     * Run read-only `EXPLAIN` on a single `SELECT` query and classify scan flags.
     *
     * @param  list<mixed>  $bindings
     * @return array{
     *   sql: string,
     *   driver: string,
     *   flags: list<string>,
     *   tables_scanned: list<string>,
     *   index_suggestion: string|null,
     *   plan_summary: string,
     *   ms: float,
     *   location: string|null,
     * }|null
     */
    public static function explainQuery(
        string $sql,
        array $bindings = [],
        ?string $connectionName = null,
        float $ms = 0.0,
        ?string $location = null,
    ): ?array {
        if (! self::isSafeToExplain($sql)) {
            return null;
        }

        try {
            /** @var ConnectionInterface $connection */
            $connection = DB::connection($connectionName);
            $rawDriver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : null;
            $driver = is_string($rawDriver) ? strtolower($rawDriver) : 'unknown';

            $parsed = match ($driver) {
                'sqlite' => self::explainSqlite($connection, $sql, $bindings),
                'mysql', 'mariadb' => self::explainMysql($connection, $sql, $bindings),
                'pgsql' => self::explainPgsql($connection, $sql, $bindings),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        if ($parsed === null) {
            return null;
        }

        $primaryTable = $parsed['tables_scanned'][0] ?? null;
        $scanMeta = $primaryTable !== null ? ($parsed['scan_meta'][$primaryTable] ?? null) : null;
        $suggestion = $primaryTable !== null
            ? ExplainIndexAdvisor::suggest(
                $sql,
                $primaryTable,
                $scanMeta['alias'] ?? null,
                $scanMeta['filter'] ?? null,
            )
            : null;

        return [
            'sql' => QueryDigest::normalize($sql),
            'driver' => $driver,
            'flags' => $parsed['flags'],
            'tables_scanned' => $parsed['tables_scanned'],
            'index_suggestion' => $suggestion,
            'plan_summary' => $parsed['summary'],
            'ms' => round($ms, 2),
            'location' => $location,
        ];
    }

    /**
     * Explain top slowest distinct `SELECT` queries captured during a request.
     *
     * @param  list<array{sql: string, bindings: list<mixed>, connection: string|null, ms: float, location: string|null}>  $rawQueries
     * @return list<array{
     *   sql: string,
     *   driver: string,
     *   flags: list<string>,
     *   tables_scanned: list<string>,
     *   index_suggestion: string|null,
     *   plan_summary: string,
     *   ms: float,
     *   location: string|null,
     * }>
     */
    public static function explainTopQueries(array $rawQueries, int $limit = 10): array
    {
        if ($rawQueries === []) {
            return [];
        }

        // Deduplicate by normalized SQL shape, keeping the slowest instance of each shape.
        /** @var array<string, array{sql: string, bindings: list<mixed>, connection: string|null, ms: float, location: string|null}> $byShape */
        $byShape = [];

        foreach ($rawQueries as $q) {
            if (! self::isSafeToExplain($q['sql'])) {
                continue;
            }

            $shape = QueryDigest::normalize($q['sql']);

            if (! isset($byShape[$shape]) || $q['ms'] > $byShape[$shape]['ms']) {
                $byShape[$shape] = $q;
            }
        }

        $candidates = array_values($byShape);
        usort($candidates, static fn (array $a, array $b): int => $b['ms'] <=> $a['ms']);

        $results = [];

        foreach (array_slice($candidates, 0, $limit) as $q) {
            $plan = self::explainQuery($q['sql'], $q['bindings'], $q['connection'], $q['ms'], $q['location']);

            if ($plan !== null) {
                $results[] = $plan;
            }
        }

        return $results;
    }

    /**
     * Parse raw SQLite `EXPLAIN QUERY PLAN` lines (pure helper, testable without a DB).
     *
     * @param  list<string>  $details
     * @return array{flags: list<string>, tables_scanned: list<string>, summary: string}
     */
    public static function parseSqlitePlan(array $details): array
    {
        $flags = [];
        $tables = [];

        foreach ($details as $line) {
            if (preg_match('/\bSCAN\s+(?:TABLE\s+)?([`"\[]?\w+[`"\]]?)(?:\s+AS\s+\w+)?(?!\s+USING\s+(?:COVERING\s+)?INDEX)/i', $line, $m) === 1
                && ! str_contains(strtoupper($line), 'USING INDEX')
                && ! str_contains(strtoupper($line), 'USING COVERING INDEX')
                && ! str_contains(strtoupper($line), 'SUBQUERY')) {
                $flags['FULL-TABLE-SCAN'] = true;
                $tables[] = trim($m[1], '`"\'[]');
            }

            if (stripos($line, 'USE TEMP B-TREE FOR ORDER BY') !== false) {
                $flags['USING-FILESORT'] = true;
            }

            if (stripos($line, 'USE TEMP B-TREE FOR GROUP BY') !== false || stripos($line, 'USE TEMP B-TREE FOR DISTINCT') !== false) {
                $flags['USING-TEMPORARY'] = true;
            }
        }

        return [
            'flags' => array_keys($flags),
            'tables_scanned' => array_values(array_unique($tables)),
            'summary' => implode(' | ', array_slice($details, 0, 4)),
        ];
    }

    /**
     * Parse raw MySQL/MariaDB `EXPLAIN` rows.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{flags: list<string>, tables_scanned: list<string>, summary: string}
     */
    public static function parseMysqlPlan(array $rows): array
    {
        $flags = [];
        $tables = [];
        $parts = [];

        foreach ($rows as $row) {
            $table = is_string($row['table'] ?? null) ? $row['table'] : '';
            $type = strtoupper(is_string($row['type'] ?? null) ? $row['type'] : '');
            $key = is_string($row['key'] ?? null) ? $row['key'] : 'none';
            $extra = is_string($row['Extra'] ?? null) ? $row['Extra'] : '';

            if ($type === 'ALL' && $table !== '') {
                $flags['FULL-TABLE-SCAN'] = true;
                $tables[] = $table;
            }

            if (stripos($extra, 'Using filesort') !== false) {
                $flags['USING-FILESORT'] = true;
            }

            if (stripos($extra, 'Using temporary') !== false) {
                $flags['USING-TEMPORARY'] = true;
            }

            $parts[] = sprintf('%s:%s(key=%s)', $table !== '' ? $table : '?', $type !== '' ? $type : '?', $key);
        }

        return [
            'flags' => array_keys($flags),
            'tables_scanned' => array_values(array_unique($tables)),
            'summary' => implode(' | ', array_slice($parts, 0, 4)),
        ];
    }

    /**
     * Parse decoded PostgreSQL `EXPLAIN (FORMAT JSON)` plan tree.
     *
     * @param  array<string, mixed>  $planNode
     * @return array{flags: list<string>, tables_scanned: list<string>, scan_meta: array<string, array{alias: ?string, filter: ?string}>, summary: string}
     */
    public static function parsePgsqlPlan(array $planNode): array
    {
        $flags = [];
        $tables = [];
        $scanMeta = [];
        $nodes = [];
        $seqScanLabels = [];

        $walk = static function (array $node) use (&$walk, &$flags, &$tables, &$scanMeta, &$nodes, &$seqScanLabels): void {
            $type = is_string($node['Node Type'] ?? null) ? $node['Node Type'] : '';
            $rel = is_string($node['Relation Name'] ?? null) ? $node['Relation Name'] : '';

            if ($type !== '') {
                $label = $rel !== '' ? "{$type}({$rel})" : $type;
                $nodes[] = $label;

                if ($type === 'Seq Scan' && $rel !== '') {
                    $seqScanLabels[$label] = true;
                }
            }

            if ($type === 'Seq Scan' && $rel !== '') {
                $flags['FULL-TABLE-SCAN'] = true;
                $tables[] = $rel;

                if (! isset($scanMeta[$rel])) {
                    $scanMeta[$rel] = [
                        'alias' => is_string($node['Alias'] ?? null) ? $node['Alias'] : null,
                        'filter' => is_string($node['Filter'] ?? null) ? $node['Filter'] : null,
                    ];
                }
            } elseif ($type === 'Sort') {
                $flags['USING-FILESORT'] = true;
            } elseif ($type === 'Materialize' || $type === 'HashAggregate') {
                $flags['USING-TEMPORARY'] = true;
            }

            if (is_array($node['Plans'] ?? null)) {
                foreach ($node['Plans'] as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
            }
        };

        $walk($planNode);

        $topNodes = array_slice($nodes, 0, 5);

        // Ensure nested Seq Scan tables are visible in the summary even when deeper than depth 5.
        foreach (array_keys($seqScanLabels) as $scanLabel) {
            if (! in_array($scanLabel, $topNodes, true)) {
                $topNodes[] = $scanLabel;
            }
        }

        return [
            'flags' => array_keys($flags),
            'tables_scanned' => array_values(array_unique($tables)),
            'scan_meta' => $scanMeta,
            'summary' => implode(' -> ', $topNodes),
        ];
    }

    /**
     * Infer a conservative `CREATE INDEX` hint strictly scoped to `$table`.
     */
    public static function suggestIndex(
        string $sql,
        string $table,
        ?string $alias = null,
        ?string $nodeFilter = null,
    ): ?string {
        return ExplainIndexAdvisor::suggest($sql, $table, $alias, $nodeFilter);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return array{flags: list<string>, tables_scanned: list<string>, summary: string}
     */
    private static function explainSqlite(ConnectionInterface $connection, string $sql, array $bindings): array
    {
        $rows = $connection->select('EXPLAIN QUERY PLAN '.$sql, $bindings);
        $details = [];

        foreach ($rows as $row) {
            $arr = (array) $row;
            $detail = $arr['detail'] ?? $arr['DETAIL'] ?? null;

            if (is_string($detail)) {
                $details[] = $detail;
            }
        }

        return self::parseSqlitePlan($details);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return array{flags: list<string>, tables_scanned: list<string>, summary: string}
     */
    private static function explainMysql(ConnectionInterface $connection, string $sql, array $bindings): array
    {
        $rows = $connection->select('EXPLAIN '.$sql, $bindings);
        $assoc = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $rowArr */
            $rowArr = (array) $row;
            $assoc[] = $rowArr;
        }

        return self::parseMysqlPlan($assoc);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return array{flags: list<string>, tables_scanned: list<string>, scan_meta?: array<string, array{alias: ?string, filter: ?string}>, summary: string}|null
     */
    private static function explainPgsql(ConnectionInterface $connection, string $sql, array $bindings): ?array
    {
        $rows = $connection->select('EXPLAIN (FORMAT JSON) '.$sql, $bindings);
        $first = isset($rows[0]) ? (array) $rows[0] : [];
        $json = $first['QUERY PLAN'] ?? null;

        if (! is_string($json)) {
            return null;
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded) || ! is_array($decoded[0] ?? null) || ! is_array($decoded[0]['Plan'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $plan */
        $plan = $decoded[0]['Plan'];

        return self::parsePgsqlPlan($plan);
    }
}
