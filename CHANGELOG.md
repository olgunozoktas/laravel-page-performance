# Changelog

## 0.7.0

- **Zero-coupling compatibility bridge with `olgunozoktas/laravel-blade-optimizer` (`ExternalBladeBridge`):**
  - You can now install [`olgunozoktas/laravel-blade-optimizer`](https://github.com/olgunozoktas/laravel-blade-optimizer) in `require` for a lean, zero-dev-bloat production Blade/HTML runtime while keeping `olgunozoktas/laravel-page-performance` in `require-dev` for profiling, 22-rule PHP/Rust static auditing, `perf:blade-plan`, and `/_perf/profiler`.
  - When `olgunozoktas/laravel-blade-optimizer` is installed, `ExternalBladeBridge` automatically mirrors `PagePerformance::optimize()` rules and flags, skips duplicate Blade precompilation and directives, and forwards span events from `BladeOptimizer::tapSpans()` into `TraceRecorder` (`/_perf/profiler`) and `BladeProfiler` (`perf:pages --json`).
  - Existing standalone installations without `laravel-blade-optimizer` continue working with zero breaking changes.
- **Deep engine, sweep, and Rust `perf-audit` hot-path optimizations (2.1x–41.6x faster across 12 measured hot paths with 0 parity diffs):**
  - **Single-pass `SvgSpriteDeduplicator` (`O(N)` chunk assembly):** eliminates `O(N*M)` string reallocations on icon-heavy HTML pages (`4.2x` faster on 200 repeated SVGs) and adds case-insensitive `<svg` detection.
  - **Faster Blade runtime, folder, and compiler (`BladeFolder`, `BladeAttributeBag`, `BladeMemoStore`, `BladeRuntime`, `BladeCompiler`, `BladeTagParser`, `BladeWrapper`, `DirectiveParser`, `FoldSafetyChecker`):** skips redundant `BladeWrapper::wrap()` compilation when a fold function is already defined, caches `unsafeFoldReasons` / `safeProps` / `BladeWrapper::functionName()` (`24.5x` faster compile-time folding across 150 calls), removes intermediate arrays from `BladeAttributeBag::merge()` (`4.5x` faster), evaluates memoized dynamic attributes once and serves hits via single-lookup `BladeRuntime::memoFetch()` (`isset`-backed), and pre-guards protected-range regexes.
  - **Low-memory `perf:pages` sweeps & single-normalization `QueryDigest` (`PageMeasurer`, `RequestMeasurement`, `QueryDigest`, `HtmlAuditor`, `SnapshotReader`):** skips `debug_backtrace()`, `QueryDigest`, `SnapshotReader`, and `HtmlAuditor` during discarded warmup passes, runs `HtmlAuditor::audit()` and caches `gzencode()` once on the median representative run only, releases duplicate raw HTML strings on non-representative runs, normalizes SQL once per unique query in `QueryDigest::of()` (`41.6x` faster), and pre-guards `HtmlAuditor` / `SnapshotReader` full-document regexes (`4.0x` / `2.1x` faster).
  - **O(1) incremental flame-chart self-time (`TraceRecorder`, `TraceMiddleware`):** accumulates child span duration directly inside `stopSpan()` (`7.6x` faster across 2,000 nested spans) and skips `gzencode()` / `finalize()` when no spans or queries were recorded.
  - **Faster PHP `CodeAuditor` + Rust `perf-audit`:** adds file-level token pre-guards across all 22 rules, eliminates duplicate `"extends Component"` scans, uses `entry.file_type()` (`d_type`) directory walking, chunked atomic work-stealing (`CHUNK = 4`), zero-allocation Rust slice window & `Cow<'_, str>` comment/PHP stripping in `planner.rs` (`3.5x` faster PHP audit, `3.3x` faster Rust scan, `2.5x` faster Rust `--plan` on synthetic 400-file benchmark; verified `0` diffs across 3,178 files and 628 components on a Laravel + Livewire application).

## 0.6.0

- **Single-file OPcache Blade component bundle (`BladeBundleCompiler`, `php artisan perf:blade:warm`):** precompiles all eligible anonymous Blade components into one OPcache-preloadable PHP file (`bootstrap/cache/perf-blade-bundle.php`), deduplicates `use` imports, skips conflicting import aliases safely, auto-loads once at production boot, and supports `--clear`.
- **Static `memo` auto-fold promotion, non-recursive call-site elision, and opt-in Octane persistent memoization:**
  - `PagePerformance::promoteStaticMemoToFold(true)` promotes 100%-static calls of pure `memo: true` components to compile-time folding (0 ms runtime, 0 memo RAM).
  - Non-recursive component call sites automatically omit `$__perfSlotsStack_*` / `$__perfDataStack_*` / `$__perfT0Stack_*` boilerplate while tracking active enclosing component hashes to keep nested recursion safe.
  - `PagePerformance::persistentMemo(true)` adds bounded, locale-isolated cross-request worker memoization for pure components under Laravel Octane / FrankenPHP / Swoole (`BladeMemoStore`, `BladeAwareStack`).
- **Reusable inline SVG sprite deduplicator (`SvgSpriteDeduplicator`, `DeduplicateSvgIcons` middleware):** hoists repeated inline `<svg>` icons on HTML responses into one compact hidden `<defs><symbol>` sprite before `</body>` while safely skipping `data-no-sprite`, gradients, masks, clip paths, filters, inner IDs, and Alpine/Livewire bindings.
- **Rust `perf-audit` `v0.2.0` & 6 new static audit rules (22 total, 100% PHP/Rust parity):**
  - Adds lock-free `AtomicUsize` work-stealing, buffered `BufWriter` JSON output, `--plan` multi-core Rust acceleration for `perf:blade-plan` (`15.1x` faster than PHP with 0 diffs), and `--changed` (`--files-from`) git-diff-only auditing.
  - Adds `livewire-unkeyed-loop`, `eloquent-select-star-livewire`, `livewire-render-queries`, `alpine-unthrottled-scroll-resize`, `blade-inline-svg-in-loop`, and `blade-fold-conditional-slot` across both PHP (`ExtendedCodeRules`) and Rust (`extra_rules.rs`).
  - Adds `.github/workflows/release-binaries.yml` to build and attach prebuilt macOS (`arm64`/`x64`) and Linux (`x64`/`arm64`) `perf-audit` binaries automatically on release tags.
- **Livewire snapshot property breakdown & deterministic CI regression gate (`SnapshotReader`, `BaselineComparator`, `perf:pages`):**
  - `--snapshot-breakdown` ranks top public properties bloating each Livewire snapshot by byte length while strictly never reading or printing property values.
  - `--save-baseline=<path>` and `--compare=<path>` (`--byte-tolerance=5`) gate CI builds on deterministic counters only (`queries`, `duplicates`, `n_plus_one`, `html_defects`, `blade_unoptimized`, `wire_bytes`, `snapshot_bytes`).

## 0.5.0

- **Dynamic pass-through folding & auto-safe prop inference (`FoldPlaceholderEngine`, `FoldSafePropAnalyzer`, `DirectiveStackGuard`):** folds anonymous components even with dynamic pass-through attributes (`:id="$id"`, `:disabled="$flag"`, `:wire:*`, `:x-data`, interpolated strings) and dynamic default/named slots; supports full `safe: [...]` / `unsafe: [...]` semantics plus opt-in `PagePerformance::optimize()->autoSafeFold(true)` to infer echo-only `@props` automatically; preserves `@verbatim` blocks and dynamic props in `@unblaze(scope: [...])`; guards conditional slots (`@if (...) <x-slot:...> @endif`); escapes dynamic bound attributes; emits zero runtime `ob_start()`/`ltrim()` on static-starting folded HTML and static slots.
- **Debug-only automatic fold dependency invalidation (`FoldManifest`):** tracks folded child paths and mtimes in the first 4 KB of compiled parent views and invalidates stale parent views automatically in local/debug mode (zero production `View::composer('*')` overhead), backed by mtime-aware `ComponentResolver` caching.
- **Collection-free `BladeAttributeBag` & full Blade tag parity:** eliminates `Illuminate\Support\Collection` allocations in `merge()`, `class()`, `style()`, `filter()`, `whereStartsWith()`, and `whereDoesntStartWith()` (~2.2x faster than Laravel's `ComponentAttributeBag`); adds direct `<x-... @class(...) @style(...)>` compilation, `:attributes="$attributes"` merging, kebab-case `@aware` key normalization with slot lookups, explicit `<x-slot:slot>`, and camelCased short-syntax kebab slots (`<x-slot:header-actions>`).
- **Unified Blade + SQL + Memory Flame-Chart Profiler & CLI (`TraceRecorder`, `TraceStore`, `TraceMiddleware`, `ProfilerHtmlRenderer`, `perf:trace:{list,show,clear}`):** opt-in local/debug tracing (`PagePerformance::debug()` / `PAGE_PERFORMANCE_DEBUG=true`, refused in production by default) with hierarchical component spans, self-time hotspots, SQL query + duplicate counts, peak RAM, wire/gzip HTML bytes, automatic optimization hints, ASCII `--tree` CLI output, path-traversal-safe ULID trace IDs, and a self-contained `/_perf/profiler` UI + floating debug card.
- **Auto-optimization advisor (`BladePlanAnalyzer`, `php artisan perf:blade-plan`):** statically scans anonymous component directories, classifies every component into `fold` (with auto-detected `safe` props), `memo`, `compile`, or `exclude`, and outputs a copy-pasteable `PagePerformance::optimize()` configuration.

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
