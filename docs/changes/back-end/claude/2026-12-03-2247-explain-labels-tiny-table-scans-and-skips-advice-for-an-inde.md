# EXPLAIN labels tiny-table scans and skips advice for an index that exists

Date: 2026-12-03 22:47 +0300. Agent: claude.

- **What changed:** QueryExplainAnalyzer labels a scanned table with fewer estimated rows than page-performance.explain_min_rows (default 100) SMALL-TABLE-SCAN. The new ExplainTableCatalog reads PostgreSQL reltuples and each table's indexes (Laravel getIndexes) once per process; no index advice when an existing index starts with the suggested columns.
- **The command:** `php artisan perf:pages --explain`
- **When to run it:** To see which slow SELECTs scan a big table without a useful index.
- **What it must never do:** Never run EXPLAIN on a statement that is not a single read-only SELECT.
