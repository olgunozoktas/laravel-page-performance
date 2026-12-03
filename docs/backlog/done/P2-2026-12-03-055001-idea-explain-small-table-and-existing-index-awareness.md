# Classify tiny-table and already-indexed sequential scans separately in `QueryExplainAnalyzer`

GitHub Issue: [#65](https://github.com/olgunozoktas/laravel-page-performance/issues/65)
Done: 2026-12-03 — branch `feat/explain-small-table-and-index-awareness`: `SMALL-TABLE-SCAN` under `explain_min_rows` (default 100), `ExplainTableCatalog` row and index lookups, no advice for an index that exists; next release after v0.12.0
Created: 2026-12-03 (UTC)
Priority: **P2**
Tags: idea, go, back-end, database
Approved: 2026-12-03
Group: Query profiling
Need: measured 2026-12-03 05:23+03:00 on a 253-page PostgreSQL Laravel application via `php artisan perf:pages --explain` — PostgreSQL planners intentionally choose `Seq Scan` on tiny tables (such as a 1-row `sessions` table or a 20-row lookup table) even when a primary key or secondary index exists, inflating `FULL-TABLE-SCAN` counts with non-actionable noise.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `QueryExplainAnalyzer::parsePgsqlPlan()` flags every `Node Type === 'Seq Scan'` node as `FULL-TABLE-SCAN` regardless of estimated row count (`Plan Rows`) or whether an index already covers the filter columns.
- On local/development databases where tables like `sessions` or small lookup tables contain fewer than ~100 rows, PostgreSQL's cost optimizer prefers `Seq Scan` over `Index Scan` even when a valid index exists.
- Recording `Plan Rows` from PostgreSQL `EXPLAIN (FORMAT JSON)` (and MySQL `rows`) lets `QueryExplainAnalyzer` distinguish `SMALL-TABLE-SCAN` (informational, e.g. `<= 100` estimated rows) from actionable `FULL-TABLE-SCAN` warnings, and optionally verify existing indexes before emitting an `index_suggestion`.

## Items

- [x] Capture `Plan Rows` in `QueryExplainAnalyzer::parsePgsqlPlan()` and `rows` in `parseMysqlPlan()`, introducing a configurable `explain_min_rows` threshold (default e.g. `100`, `0` to include all) so tiny tables are labeled `SMALL-TABLE-SCAN` instead of `FULL-TABLE-SCAN`.
- [x] Add a read-only driver-specific index lookup (cached once per connection/table per sweep) so `ExplainIndexAdvisor` skips suggesting an index whose leading columns are already covered by an existing index.
- [x] Add unit/feature tests in `tests/Feature/EloquentCacheExplainAndPhpAuditTest.php` covering `Plan Rows` classification and existing-index suppression.

## Acceptance

- `./vendor/bin/pest tests/Feature/EloquentCacheExplainAndPhpAuditTest.php` passes with assertions verifying small-table vs large-table `Seq Scan` classification and existing-index suppression.
- The owner sees: `php artisan perf:pages --explain` surfaces only genuine missing-index full table scans instead of 1-row `sessions` scans.
