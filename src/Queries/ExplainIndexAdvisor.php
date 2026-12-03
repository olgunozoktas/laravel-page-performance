<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Queries;

/**
 * Table-scoped conservative `CREATE INDEX` advisor for {@see QueryExplainAnalyzer}.
 *
 * Ensures suggested index columns strictly belong to the sequentially scanned
 * table (never attributing outer query `WHERE` columns to an inner joined or
 * subquery table) and never recommends a redundant single-column primary key
 * index on `id`.
 */
final readonly class ExplainIndexAdvisor
{
    /** @var list<string> */
    private const array IGNORED_WHERE_WORDS = [
        'and', 'or', 'not', 'null', 'true', 'false', 'select', 'where',
        'from', 'join', 'exists', 'case', 'when', 'then', 'else', 'end',
        'coalesce', 'lower', 'upper', 'greatest', 'least', 'now', 'array',
    ];

    /** @var list<string> */
    private const array IGNORED_ORDER_WORDS = [
        'asc', 'desc', 'nulls', 'first', 'last', 'rand', 'random',
    ];

    /**
     * Infer a conservative index hint strictly scoped to `$table`.
     *
     * When PostgreSQL supplies a per-node `Filter` string for the `Seq Scan`
     * node, columns are extracted from that node's own filter first. Otherwise
     * columns are matched only when qualified by `$table.` / `$alias.` or when
     * `$table` is the single outer `FROM` table of `$sql`.
     */
    public static function suggest(
        string $sql,
        string $table,
        ?string $alias = null,
        ?string $nodeFilter = null,
    ): ?string {
        $cols = self::suggestColumns($sql, $table, $alias, $nodeFilter);

        return $cols === null ? null : self::format($table, $cols);
    }

    /**
     * The columns of the index that {@see suggest()} would name, or null when it names none.
     *
     * @return non-empty-list<string>|null
     */
    public static function suggestColumns(
        string $sql,
        string $table,
        ?string $alias = null,
        ?string $nodeFilter = null,
    ): ?array {
        $cols = [];

        if (is_string($nodeFilter) && $nodeFilter !== '') {
            $cols = self::extractColumnsFromNodeFilter($nodeFilter);
        }

        if ($cols === []) {
            $cols = self::extractColumnsFromSql($sql, $table, $alias);
        }

        $cols = array_values(array_unique(array_slice($cols, 0, 4)));

        // Never suggest a single-column index on primary key `id` alone.
        if ($cols === [] || $cols === ['id']) {
            return null;
        }

        return $cols;
    }

    /**
     * @param  non-empty-list<string>  $cols
     */
    public static function format(string $table, array $cols): string
    {
        return sprintf('Consider index on %s(%s)', $table, implode(', ', $cols));
    }

    /**
     * True when one existing index starts with exactly these columns, in this order (case is ignored).
     *
     * @param  list<string>  $cols
     * @param  list<list<string>>  $existingIndexes  the column list of each index of the table
     */
    public static function coveredByExistingIndex(array $cols, array $existingIndexes): bool
    {
        if ($cols === []) {
            return false;
        }

        $wanted = array_map(strtolower(...), $cols);

        foreach ($existingIndexes as $indexColumns) {
            $leading = array_map(strtolower(...), array_slice($indexColumns, 0, count($wanted)));

            if ($leading === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract column names from a PostgreSQL `Seq Scan` `Filter` expression
     * such as `((status = 'active'::text) AND (position_key = $1))`.
     *
     * @return list<string>
     */
    private static function extractColumnsFromNodeFilter(string $filter): array
    {
        $cols = [];
        // Strip quoted string literals and type casts (`::text`, `::numeric`) before scanning identifiers.
        $cleaned = preg_replace("/'(?:[^']|'')*'/", "''", $filter) ?? $filter;
        $cleaned = preg_replace('/::[a-z0-9_\[\]\s]+/i', '', $cleaned) ?? $cleaned;

        if (preg_match_all('/(?:[`"\[]?\w+[`"\]]?\.)?[`"\[]?([a-z_][a-z0-9_]*)[`"\]]?\s*(?:=|!=|<>|<|>|<=|>=|\bin\b|\bis\b|\blike\b|\bany\b)/i', $cleaned, $m) > 0) {
            foreach ($m[1] as $col) {
                $lower = strtolower($col);

                if (! in_array($lower, self::IGNORED_WHERE_WORDS, true)) {
                    $cols[] = $col;
                }
            }
        }

        return $cols;
    }

    /**
     * @return list<string>
     */
    private static function extractColumnsFromSql(string $sql, string $table, ?string $alias): array
    {
        $primaryTable = self::primaryFromTable($sql);
        $isPrimaryTable = $primaryTable !== null && strcasecmp($primaryTable, $table) === 0;
        $qualifiers = array_values(array_filter(array_unique([
            strtolower($table),
            $alias !== null && $alias !== '' ? strtolower($alias) : null,
        ])));

        $cols = [];

        if ($isPrimaryTable) {
            // Strip parenthesized subqueries `(select ...)` so subquery columns don't pollute outer table suggestions.
            $outerSql = self::stripSubqueries($sql);

            if (preg_match('/\bwhere\b(.+?)(?:\border\s+by\b|\bgroup\s+by\b|\blimit\b|$)/is', $outerSql, $wm) === 1) {
                self::collectQualifiedOrLocalColumns($wm[1], $qualifiers, true, $cols);
            }

            if (preg_match('/\border\s+by\b(.+?)(?:\blimit\b|$)/is', $outerSql, $om) === 1) {
                self::collectOrderColumns($om[1], $qualifiers, $cols);
            }

            return $cols;
        }

        // Non-primary (joined or subquery) scanned table: ONLY accept columns explicitly qualified with `$table.` / `$alias.`!
        self::collectQualifiedOrLocalColumns($sql, $qualifiers, false, $cols);

        return $cols;
    }

    /**
     * @param  list<string>  $qualifiers
     * @param  list<string>  $cols
     */
    private static function collectQualifiedOrLocalColumns(
        string $fragment,
        array $qualifiers,
        bool $allowUnqualified,
        array &$cols,
    ): void {
        $pattern = '/(?:[`"\[]?(\w+)[`"\]]?\.)?[`"\[]?([a-z_][a-z0-9_]*)[`"\]]?\s*(?:=|!=|<>|<|>|<=|>=|\bin\b|\bis\b|\bbetween\b|\blike\b)/i';

        if (preg_match_all($pattern, $fragment, $matches, PREG_SET_ORDER) === 0) {
            return;
        }

        foreach ($matches as $m) {
            $owner = strtolower($m[1]);
            $col = $m[2];
            $lowerCol = strtolower($col);

            if (in_array($lowerCol, self::IGNORED_WHERE_WORDS, true)) {
                continue;
            }

            if ($owner !== '') {
                if (! in_array($owner, $qualifiers, true)) {
                    continue;
                }
            } elseif (! $allowUnqualified) {
                continue;
            }

            $cols[] = $col;
        }
    }

    /**
     * @param  list<string>  $qualifiers
     * @param  list<string>  $cols
     */
    private static function collectOrderColumns(string $orderClause, array $qualifiers, array &$cols): void
    {
        if (preg_match_all('/(?:[`"\[]?(\w+)[`"\]]?\.)?[`"\[]?([a-z_][a-z0-9_]*)[`"\]]?/i', $orderClause, $matches, PREG_SET_ORDER) === 0) {
            return;
        }

        foreach ($matches as $m) {
            $owner = strtolower($m[1]);
            $col = $m[2];
            $lowerCol = strtolower($col);

            if (in_array($lowerCol, self::IGNORED_ORDER_WORDS, true)) {
                continue;
            }

            if ($owner !== '' && ! in_array($owner, $qualifiers, true)) {
                continue;
            }

            $cols[] = $col;
        }
    }

    private static function primaryFromTable(string $sql): ?string
    {
        if (preg_match('/\bfrom\s+[`"\[]?([a-z_][a-z0-9_]*)[`"\]]?/i', $sql, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private static function stripSubqueries(string $sql): string
    {
        return preg_replace('/\(\s*select\b[^()]*\)/is', '(subquery)', $sql) ?? $sql;
    }
}
