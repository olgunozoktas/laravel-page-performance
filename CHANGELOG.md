# Changelog

## 0.4.1

- **Fix stale `BladeRuntime` singleton across Laravel container refreshes (`src/Blade/BladeRuntime.php`, `src/PagePerformanceServiceProvider.php`):** validates `BladeRuntime::instance()` against the active `Container::getInstance()` and clears any stale instance on service provider registration so multi-test Pest/PHPUnit suites and Octane container rebuilds never invoke a flushed container's `BladeCompiler`.

## 0.4.0

- **Lean zero-buffer Blade wrapper & leaf fast-path (`src/Blade/`):** strips leading comment-only PHP tags and whitespace at compile time so static-starting components omit runtime `ob_start()`/`ob_get_clean()`/`ltrim()` buffering; omits unused `$attributes`, `$slot`, and `$__env` allocations; emits compact single-statement `@props` resolution; skips `pushData()`/`popData()`/`try-finally` on self-closing leaf components.
- **Persistent `ComponentResolver` & Octane-safe caches:** caches path resolution and component strategies across multi-view compilation (invalidated automatically via `BladeConfig::revision()`); preserves `BladeRuntime::$compiledPaths` across non-debug Octane requests; adds a zero-`serialize()` fast scalar path in `BladeRuntime::memoKey()`.
- **Opt-in compile-time HTML whitespace compaction (`BladeWhitespaceCompactor`):** enable via `PagePerformance::optimize()->minifyWhitespace(true)` or `page-performance.blade.minify_whitespace` to strip non-conditional HTML comments and structural inter-tag whitespace at compile time (zero runtime CPU cost; preserves `<pre>`, `<code>`, `<textarea>`, `<script>`, `<style>`, Livewire `<!--[if ...` markers, and inline phrasing spacing).
- **Faster static auditing (`CodeAuditor` + Rust `perf-audit`):** O(1) early skip on plain non-Blade/non-Component PHP classes, `str_contains()` pre-guards before PCRE2 regexes, zero-allocation ASCII case-insensitive matching in Rust, and `panic = "abort"` release profile (smaller binary, ~48% less Rust user CPU, 100% PHP/Rust parity).
- **Expanded HTML & resource telemetry:** adds `inline-svg-bloat` and `inline-script-heavy` characteristics to `HtmlAuditor` and exports per-page `resources` (`cpu_ms`, `peak_memory_mb`) in `perf:pages --json`.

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
