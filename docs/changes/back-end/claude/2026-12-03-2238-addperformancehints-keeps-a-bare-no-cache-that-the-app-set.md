# AddPerformanceHints keeps a bare no-cache that the app set

Date: 2026-12-03 22:38 +0300. Agent: claude.

- **What changed:** hasAppCachePolicy() reads the Cache-Control directives that the app set (HeaderBag::$cacheControl, through a bound closure), so a bare no-cache is kept. When a Symfony release has no such property, it falls back to the computed-header check.
- **The command:** `vendor/bin/pest tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php`
- **When to run it:** After a change to AddPerformanceHints; then run bin/sync-blade-optimizer --apply.
- **What it must never do:** Never treat Symfony's computed default (no-cache, private) as an app policy.
