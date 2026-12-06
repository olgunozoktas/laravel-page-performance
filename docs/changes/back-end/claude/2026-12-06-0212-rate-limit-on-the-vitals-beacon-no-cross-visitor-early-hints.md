# Rate limit on the vitals beacon, no cross-visitor Early Hints cache for personal requests, smaller Composer dist

Date: 2026-12-06 02:12 +0200. Agent: claude.

- **What changed:**
  - `WebVitalsController::registerRoute()` registers `POST /_perf/vitals` with `ThrottleRequests:<n>,1`. The limit is
    `page-performance.vitals.throttle` (default 60 beacons per minute for each client IP; 0 = no limit).
  - `AddPerformanceHints` (with `auto_early_hints`) reads the `Link` header of a personal request (an `Authorization`
    or `PHP_AUTH_USER` header, or a `login_*` session key) from its own body, and does not put it in the route cache.
  - `.gitattributes` marks `docs/`, `assets/`, `.github/`, `AGENTS.md` and `CLAUDE.md` as `export-ignore`. The dist
    zip went from 415.5 KB to 344.9 KB (2026-12-06, `git archive --format=zip HEAD | wc -c`).
- **The command:** `vendor/bin/pest tests/Feature/VitalsThrottleAndPersonalEarlyHintsTest.php tests/Unit/DistExportIgnoreTest.php`
- **When to run it:** after a change to the vitals route, to `AddPerformanceHints::appendAutoEarlyHints()`, or to
  `.gitattributes`.
- **What it must never do:** never `export-ignore` `.claude/` (the README tells users to copy the skill from
  `vendor/`), and never cache a `Link` header that a personal request produced.
