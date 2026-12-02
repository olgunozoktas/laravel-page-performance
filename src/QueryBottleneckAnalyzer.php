<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

/**
 * Ranks database queries by cumulative time and flags actionable SQL bottlenecks
 * (`SLOW`, `DUP`, `N+1`, `SELECT *`, `LEADING-%`, `FUNC-IN-WHERE`, `OFFSET`, `ORDER-RAND`).
 *
 * ZERO RAW BINDINGS: consumes already-fingerprinted QueryDigest entries (or
 * checks leading-wildcard booleans at the boundary) so PII never enters reports.
 */
final readonly class QueryBottleneckAnalyzer
{
    public const float DEFAULT_SLOW_QUERY_MS = 50.0;

    /**
     * Resolve `page-performance.slow_query_ms` safely even outside a booted container.
     */
    public static function configuredSlowThresholdMs(): float
    {
        if (function_exists('app') && app()->bound('config')) {
            $value = config('page-performance.slow_query_ms', self::DEFAULT_SLOW_QUERY_MS);

            if (is_numeric($value)) {
                return max(0.0, (float) $value);
            }
        }

        return self::DEFAULT_SLOW_QUERY_MS;
    }

    /**
     * Detect whether a serialized/JSON binding string carries a leading `%`
     * wildcard for a `LIKE` query, returning only a boolean (zero PII retained).
     */
    public static function hasLeadingWildcardBinding(string $sql, string $rawBindings): bool
    {
        if (stripos($sql, 'like') === false || $rawBindings === '' || ! str_contains($rawBindings, '%')) {
            return false;
        }

        return preg_match('/s:\d+:"%/', $rawBindings) === 1
            || preg_match('/(?:^|\[|,)\s*"%/', $rawBindings) === 1;
    }

    /**
     * Detect whether raw query bindings carry a leading `%` wildcard for a
     * `LIKE` query, returning only a boolean (zero PII retained).
     *
     * @param  array<array-key, mixed>  $bindings
     */
    public static function hasLeadingWildcardInBindings(string $sql, array $bindings): bool
    {
        if (stripos($sql, 'like') === false || $bindings === []) {
            return false;
        }

        foreach ($bindings as $value) {
            if (is_string($value) && str_starts_with($value, '%')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deterministic SQL anti-pattern flags derived from a SQL statement alone.
     *
     * `SELECT *` intentionally matches only a top-level wildcard projection so
     * `SELECT count(*)` and `WHERE EXISTS (SELECT * FROM ...)` never trigger.
     *
     * @return list<string>
     */
    public static function sqlFlags(string $sql, bool $hasLeadingWildcard = false): array
    {
        $flags = [];

        if (preg_match('/^\s*select\s+(?:distinct\s+)?(?:(?:[`"\[]?\w+[`"\]]?\.)+)?\*(?:\s*,|\s+from\b)/i', $sql) === 1) {
            $flags[] = 'SELECT *';
        }

        if ($hasLeadingWildcard || preg_match('/\bi?like\s+[\'"]%/i', $sql) === 1) {
            $flags[] = 'LEADING-%';
        }

        if (preg_match('/\bwhere\b[^;]*\b(?:lower|upper|date|year|month|day|substr|substring|trim|coalesce)\s*\(/i', $sql) === 1) {
            $flags[] = 'FUNC-IN-WHERE';
        }

        if (preg_match('/\boffset\s+(?:\?(?!\w)|[1-9]\d{2,}\b)/i', $sql) === 1) {
            $flags[] = 'OFFSET';
        }

        if (preg_match('/\border\s+by\s+(?:rand|random)\s*\(\s*\)/i', $sql) === 1) {
            $flags[] = 'ORDER-RAND';
        }

        return $flags;
    }

    /**
     * Group a request's queries by normalized SQL shape, ranked by cumulative time.
     *
     * @return list<array{
     *   sql: string,
     *   runs: int,
     *   distinct_bindings: int,
     *   avoidable: int,
     *   total_ms: float,
     *   max_ms: float,
     *   avg_ms: float,
     *   flags: list<string>,
     *   location: string|null,
     * }>
     */
    public static function analyzeDigest(
        QueryDigest $digest,
        float $slowThresholdMs = self::DEFAULT_SLOW_QUERY_MS,
        int $limit = 15,
    ): array {
        $entries = $digest->entries();

        if ($entries === []) {
            return [];
        }

        /**
         * @var array<string, array{
         *   sql: string,
         *   runs: int,
         *   binding_counts: array<string, int>,
         *   total_ms: float,
         *   max_ms: float,
         *   location: string|null,
         *   leading_wildcard: bool,
         * }> $groups
         */
        $groups = [];

        foreach ($entries as $entry) {
            $sql = $entry['sql'];
            $ms = max(0.0, $entry['ms']);

            if (! isset($groups[$sql])) {
                $groups[$sql] = [
                    'sql' => $sql,
                    'runs' => 0,
                    'binding_counts' => [],
                    'total_ms' => 0.0,
                    'max_ms' => 0.0,
                    'location' => $entry['location'],
                    'leading_wildcard' => false,
                ];
            }

            $groups[$sql]['runs']++;
            $groups[$sql]['binding_counts'][$entry['bindings']] = ($groups[$sql]['binding_counts'][$entry['bindings']] ?? 0) + 1;
            $groups[$sql]['total_ms'] += $ms;

            if ($ms > $groups[$sql]['max_ms']) {
                $groups[$sql]['max_ms'] = $ms;
            }

            if ($groups[$sql]['location'] === null && $entry['location'] !== null) {
                $groups[$sql]['location'] = $entry['location'];
            }

            if ($entry['leading_wildcard']) {
                $groups[$sql]['leading_wildcard'] = true;
            }
        }

        $shapes = [];

        foreach ($groups as $group) {
            $distinct = count($group['binding_counts']);
            $avoidable = 0;

            foreach ($group['binding_counts'] as $count) {
                if ($count > 1) {
                    $avoidable += $count - 1;
                }
            }

            $flags = [];

            if ($group['max_ms'] >= $slowThresholdMs) {
                $flags[] = 'SLOW';
            }

            if ($avoidable > 0) {
                $flags[] = 'DUP';
            }

            if ($distinct >= QueryDigest::N_PLUS_ONE_THRESHOLD) {
                $flags[] = 'N+1';
            }

            foreach (self::sqlFlags($group['sql'], $group['leading_wildcard']) as $sqlFlag) {
                $flags[] = $sqlFlag;
            }

            $shapes[] = [
                'sql' => $group['sql'],
                'runs' => $group['runs'],
                'distinct_bindings' => $distinct,
                'avoidable' => $avoidable,
                'total_ms' => round($group['total_ms'], 2),
                'max_ms' => round($group['max_ms'], 2),
                'avg_ms' => round($group['total_ms'] / $group['runs'], 2),
                'flags' => $flags,
                'location' => $group['location'],
            ];
        }

        usort($shapes, static fn (array $a, array $b): int => ($b['total_ms'] <=> $a['total_ms'])
            ?: ($b['max_ms'] <=> $a['max_ms'])
            ?: ($b['runs'] <=> $a['runs'])
            ?: strcmp($a['sql'], $b['sql']));

        return $limit > 0 ? array_slice($shapes, 0, $limit) : $shapes;
    }

    /**
     * Per-page top query shapes for `--queries --json` output.
     *
     * @param  list<PageResult>  $results
     * @return array<string, list<array{
     *   sql: string,
     *   runs: int,
     *   distinct_bindings: int,
     *   avoidable: int,
     *   total_ms: float,
     *   max_ms: float,
     *   avg_ms: float,
     *   flags: list<string>,
     *   location: string|null,
     * }>>
     */
    public static function collectAcrossPages(
        array $results,
        float $slowThresholdMs = self::DEFAULT_SLOW_QUERY_MS,
        int $limitPerPage = 10,
    ): array {
        $breakdown = [];

        foreach ($results as $result) {
            $run = $result->representative();

            if (! $run instanceof RequestMeasurement || $run->queries->count() === 0) {
                continue;
            }

            $breakdown[$result->route->label()] = self::analyzeDigest($run->queries, $slowThresholdMs, $limitPerPage);
        }

        return $breakdown;
    }

    /**
     * Flattened top query bottlenecks across every measured page/request,
     * ranked by cumulative time for terminal display.
     *
     * @param  list<PageResult>  $results
     * @return list<array{
     *   page: string,
     *   sql: string,
     *   runs: int,
     *   distinct_bindings: int,
     *   avoidable: int,
     *   total_ms: float,
     *   max_ms: float,
     *   avg_ms: float,
     *   flags: list<string>,
     *   location: string|null,
     * }>
     */
    public static function flattenAcrossPages(
        array $results,
        float $slowThresholdMs = self::DEFAULT_SLOW_QUERY_MS,
        int $limit = 25,
    ): array {
        $rows = [];

        foreach (self::collectAcrossPages($results, $slowThresholdMs, 0) as $page => $shapes) {
            foreach ($shapes as $shape) {
                $rows[] = ['page' => $page, ...$shape];
            }
        }

        usort($rows, static fn (array $a, array $b): int => ($b['total_ms'] <=> $a['total_ms'])
            ?: ($b['max_ms'] <=> $a['max_ms'])
            ?: ($b['runs'] <=> $a['runs'])
            ?: strcmp($a['page'], $b['page'])
            ?: strcmp($a['sql'], $b['sql']));

        return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
    }

    /**
     * Rank raw SQL shape aggregates captured by `TraceRecorder` by cumulative time.
     *
     * @param  array<string, array{runs: int, total_ms: float, max_ms: float, flags: array<string, true>}>  $shapes
     * @return list<array{sql: string, runs: int, total_ms: float, max_ms: float, flags: list<string>}>
     */
    public static function rankTraceShapes(
        array $shapes,
        float $slowThresholdMs = self::DEFAULT_SLOW_QUERY_MS,
        int $limit = 15,
    ): array {
        $rows = [];

        foreach ($shapes as $sql => $shape) {
            $flags = [];

            if ($shape['max_ms'] >= $slowThresholdMs) {
                $flags[] = 'SLOW';
            }

            if ($shape['runs'] > 1) {
                $flags[] = 'DUP';
            }

            foreach (array_keys($shape['flags']) as $flag) {
                $flags[] = $flag;
            }

            $rows[] = [
                'sql' => $sql,
                'runs' => $shape['runs'],
                'total_ms' => round($shape['total_ms'], 2),
                'max_ms' => round($shape['max_ms'], 2),
                'flags' => $flags,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['total_ms'] <=> $a['total_ms'])
            ?: ($b['max_ms'] <=> $a['max_ms'])
            ?: ($b['runs'] <=> $a['runs'])
            ?: strcmp($a['sql'], $b['sql']));

        return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
    }
}
