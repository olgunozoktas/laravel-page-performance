# New item #117: perf:pages clears the once() memo before each measured request

Date: 2026-12-20 23:08 +0300. Agent: claude.

- **What changed:** one new backlog idea: [`docs/backlog/P3-2026-12-20-200706-idea-perf-pages-flushes-once-between-requests.md`](../../../backlog/P3-2026-12-20-200706-idea-perf-pages-flushes-once-between-requests.md) ([#117](https://github.com/olgunozoktas/laravel-page-performance/issues/117)). perf:pages runs every request in one process and never calls `Illuminate\Support\Once::flush()`, so the warm-up's `once()` memo answers the measured requests and their query count is too low.
- **The command:** `backlog-sweep --ready lists the item after the owner's go`
- **When to run it:** before an agent picks the next backlog item
- **What it must never do:** the item changes no code; the fix must never change the query count of a page that does not use `once()`
