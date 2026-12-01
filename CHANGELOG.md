# Changelog

## 0.3.0

- **Unified Blade anonymous component optimizer (`src/Blade/`):** compiles anonymous `<x-...>` components into OPcache-friendly PHP functions, adds bounded per-request memoization (supporting both self-closing and static-slot components, default cap `2048`), and adds compile-time static HTML folding with `@unblaze(scope: [...]) ... @endunblaze` dynamic islands.
  - Supports `PagePerformance::optimize()->in(...)`, `->includeVendorAnonymous()`, `@perf(...)`, `@blaze(...)`, and `@unblaze`.
  - Fixes six upstream Blaze edge cases: `$app` prop shadowing, `@aware` inside Blade comments/strings, unsafe folding of dynamic global state (`auth()`, `session()`, `request()`, `@csrf`, `$errors`, `now()`, `route()`, `__()`, `DB::`, Livewire tags), `view()`/`@include()` breakage (uses isolated `storage/framework/views/perf-blade/`), unbounded memo memory growth, and global `View::composer('*')` overhead.
  - Registers zero profiling listeners in production, supports Laravel Octane state flushing (`PagePerformance::flushState()`), and delegates cleanly if `livewire/blaze` is installed for Flux UI.
- **Deterministic SEO and Core Web Vitals HTML audit in `perf:pages`:** checks full HTML responses (`<html`) for SEO defects (`missing-html-lang`, `missing-title`, `missing-meta-description`, `missing-h1`, `multiple-h1`, `image-missing-alt`), Core Web Vitals defects (`render-blocking-script`, `font-preload-no-crossorigin`, `image-missing-dimensions`, `lcp-lazy-conflict`, `excess-high-priority`, `duplicate-alpine`), and characteristics (`missing-canonical`, `large-dom`, `alpine-data-heavy`). Supports `--no-html-audit` and per-check `page-performance.html_checks` overrides.
- **Multi-tenant `--host=` option** on `perf:pages` (and `page-performance.host` config) for subdomain-routed applications, plus per-component Blade optimizer telemetry in `perf:pages --json`.
- **Instant-page helpers:** `@perfSpeculationRules` Blade directive (Speculation Rules API with safe exclusions for `/logout`, `/admin`, `/livewire-*`, `[wire\:navigate]`, `[data-no-speculate]`, `[rel~=nofollow]`) and opt-in `AddPerformanceHints` middleware (HTTP `Link` preload headers for Early Hints + safe public `Cache-Control` that refuses pages carrying CSRF tokens, session cookies, or Livewire snapshots).
- **Static Blade, Livewire, Alpine, and CWV auditor (`php artisan perf:audit`):** 16 deterministic rules across `blade`, `livewire`, `alpine`, and `cwv`. Runs in pure PHP with zero extra dependencies, and automatically accelerates when the optional zero-dependency multi-core Rust CLI (`rust/perf-audit/`, built with `bin/build-rust.sh`) is present.

## 0.2.0

- New command `perf:requests`: it measures the requests that the host names in `page-performance.requests`, with
  any method, headers and a JSON body, and prints the same report as `perf:pages`.
- New config keys `requests` and `fixture`, and the interface `Olgun\PagePerformance\RequestFixture`: the host makes
  the rows that a request needs, and a request names their values as `{fixture.key}`.
- Each run of a request is in a database transaction that is rolled back. An outbound HTTP call is refused, and its
  row fails with `outbound call refused`. Mail goes to an `array` mailer and a queued job to a `null` queue.
- `perf:requests` judges the budgets of `page-performance.budgets`, keyed by the request name.
- `perf:pages` sends its pages as before, and its report does not change.
