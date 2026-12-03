# archive #73 incremental Blade bundle builds: the warm is fast already

Date: 2026-12-03 23:54 +0300. Agent: claude.

- **What changed:** The idea #73 (incremental builds for the perf:blade:warm bundle) moved to docs/backlog/archive/. On 2026-12-03 a warm of 500 anonymous components took 313-355 ms compile time cold and 301-375 ms after one changed component, far under the item bar of a few seconds. The bundle is already published atomically (temp file, then rename). The issue closes as not planned. No code changed.
- **The command:** `php -d opcache.enable_cli=1 artisan perf:blade:warm`
- **When to run it:** Before you open the idea again: time a cold and a one-change warm on the application first.
- **What it must never do:** Never build an incremental key store without a measured warm time of several seconds.
