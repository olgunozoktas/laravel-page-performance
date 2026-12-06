<?php

declare(strict_types=1);

/*
 * What `perf:pages` and `perf:requests` measure, how often, and what each page
 * and named request is allowed to cost.
 *
 * Publish with:
 *   php artisan vendor:publish --tag=page-performance-config
 */
return [

    /*
     * Route NAME prefixes to measure. Empty means every parameterless GET
     * route, which is the right default for an application that has not
     * decided yet.
     */
    'include' => [],

    /*
     * Routes to skip, each with the reason. A reason is required rather than
     * encouraged: an exclusion with no reason becomes permanent the moment
     * whoever added it forgets why, and a page that silently stopped being
     * measured reads exactly like a page with no problems.
     */
    'exclude' => [],

    /*
     * Values for the routes that take a parameter. A route with a parameter is
     * skipped until every required parameter has a value here (or from
     * `--param=route.name:parameter=value`, which wins for one run). The
     * package never guesses a value: a guessed value answers 404, and a 404
     * would rank as the fastest page.
     *
     * Each entry: 'posts.show' => ['post' => 'hello-world'].
     *
     * The values point at rows of the local database. A value whose row is
     * gone answers 404, and the report shows that page as NOT THE PAGE.
     */
    'parameters' => [],

    /*
     * Iterations per page. The FIRST is always discarded and reported
     * separately as `cold`, because the first request handled in a PHP process
     * costs a fixed amount — measured at about 90 ms on one real application,
     * where a page that steady-states at 42 ms read 150 ms when it ran first.
     * A sweep without this ranks pages by visit order and calls it cost.
     */
    'warmup' => 1,

    /*
     * The memory floor of one sweep. Every page is measured in this one process, and the views, the query log and the
     * Livewire profile of ~200 pages do not fit PHP's CLI default of 128M (a sweep of 194 pages of a Laravel
     * application ended in "Allowed memory size of 134217728 bytes exhausted" at that default). A higher limit, or
     * -1, is kept; null or '' leaves the limit as it is.
     */
    'memory_limit' => env('PAGE_PERFORMANCE_MEMORY_LIMIT', '1G'),
    'iterations' => 5,

    /*
     * Individual SQL query threshold in milliseconds used by `--queries`,
     * `QueryDigest::slowQueries()`, and `TraceRecorder` to flag `SLOW` queries.
     * Advisory profiling only — never part of deterministic CI budget gates.
     */
    'slow_query_ms' => (float) env('PAGE_PERFORMANCE_SLOW_QUERY_MS', 50.0),

    /*
     * `--explain`: a sequentially scanned table with fewer estimated rows than this is a
     * `SMALL-TABLE-SCAN` (information: a planner reads a tiny table in full even with an index),
     * not a `FULL-TABLE-SCAN`. The estimate comes from MySQL's `EXPLAIN` rows, PostgreSQL's
     * unfiltered `Plan Rows` or `pg_class.reltuples`; SQLite gives none. 0 keeps every scan.
     */
    'explain_min_rows' => (int) env('PAGE_PERFORMANCE_EXPLAIN_MIN_ROWS', 100),

    /*
     * Maximum hydrated Eloquent models per request before flagging
     * `model-hydration-heavy` (bulk data fetch / missing select/pagination).
     */
    'hydration_threshold' => (int) env('PAGE_PERFORMANCE_HYDRATION_THRESHOLD', 500),

    /*
     * Maximum redundant same-key cache reads in a single request before
     * flagging `cache-duplicate-reads` (use `Cache::memo()`).
     */
    'cache_duplicate_threshold' => (int) env('PAGE_PERFORMANCE_CACHE_DUPLICATE_THRESHOLD', 3),

    /*
     * `livewire-lazy-candidate` (a characteristic, never a defect): a nested Livewire
     * child whose parent spent at least `min_ms` rendering it, and at least 25% of
     * the parent's render. Lazy loading moves that render out of the first response,
     * so it helps only when the first paint does not need the child: list each child
     * that the first paint needs in `ignore` (component names, e.g. 'dashboard.chart').
     */
    'livewire_lazy' => [
        'min_ms' => (float) env('PAGE_PERFORMANCE_LIVEWIRE_LAZY_MIN_MS', 20.0),
        'ignore' => [],
    ],

    /*
     * Which editor a clickable `where` link should open.
     *
     * phpstorm · idea · vscode · cursor · sublime · textmate · zed · file
     * Empty disables the links and prints plain text.
     *
     * Links are emitted as OSC 8 escapes and ONLY when the output is a real
     * terminal — piping to a file or a pager would otherwise fill it with
     * control characters and stop a grep matching the paths.
     */
    'editor' => env('PAGE_PERFORMANCE_EDITOR', 'phpstorm'),

    /*
     * Whether to emit clickable-link escapes at all.
     *
     * `auto` checks TERM_PROGRAM against the terminals known to render OSC 8.
     * macOS Terminal.app is NOT one of them — it renders the escape as nothing,
     * so a report that emitted them anyway told the reader a column was
     * clickable when it was not. Use `--open=N` there instead.
     *
     * auto · always · never
     */
    'hyperlinks' => env('PAGE_PERFORMANCE_HYPERLINKS', 'auto'),

    /*
     * Ceilings the host's own test asserts. DETERMINISTIC COUNTERS ONLY —
     * never a millisecond, which changes on every machine and every run.
     *
     * Each entry:
     *   'route.name' => [
     *       'queries' => 12, 'duplicates' => 0, 'bytes' => 90_000, 'components' => 2,
     *       'measured' => '2026-08-26',
     *       'why' => 'Why it is that number, and what would justify raising it.',
     *   ],
     *
     * Measure them rather than guessing: `php artisan perf:pages --json`.
     * Use a ceiling with headroom, never an exact match — an exact assertion
     * breaks on every unrelated change and gets raised without being read.
     */
    'budgets' => [],

    /*
     * Pages and named requests deliberately not budgeted, and why.
     * `route.name => 'reason'` or `request name => 'reason'`.
     */
    'unbudgeted' => [],

    /*
     * The named requests of `perf:requests`: any method, headers and a JSON
     * body. Each run is in a database transaction that is rolled back, and
     * an outbound HTTP call fails the row ("outbound call") without leaving
     * the process. A budget for a request uses its name as the key.
     *
     * Each entry:
     *   'posts.store' => [
     *       'method' => 'POST',
     *       'path' => '/api/posts',
     *       'headers' => ['Authorization' => 'Bearer {fixture.token}'],
     *       'json' => ['title' => 'Hello', 'author_id' => '{fixture.user_id}'],
     *   ],
     *
     * `Accept: application/json` is added when no Accept header is named, and
     * `Content-Type: application/json` when the entry has a body.
     */
    'requests' => [],

    /*
     * Request host for `perf:pages` (multi-tenant apps that resolve the tenant
     * from the subdomain). `--host=` on the command line wins for one run.
     */
    'host' => env('PAGE_PERFORMANCE_HOST'),

    /*
     * Session guard used when signing in with `--as=` on `perf:pages` and
     * `perf:blade-parity`. Keeps the session key bound to the session guard
     * even after a token-guard API route changes the default guard in-process.
     */
    'guard' => env('PAGE_PERFORMANCE_GUARD', 'web'),

    /*
     * Optional extra resets run between renders in `perf:blade-parity`.
     *
     * By default `perf:blade-parity` calls `Kernel::terminate()`, forgets
     * `scoped()` instances, flushes View/Livewire/Vite/Cookie/Session/Context
     * state, and evicts non-framework singletons resolved for the first time
     * during a render. List any boot-resolved singleton abstract (string) or
     * custom reset callback (`callable(Application): void`) here if your app
     * holds per-request state in a boot-initialized singleton or static property.
     */
    'parity_reset' => [],

    /*
     * Extra normalizers for `perf:blade-parity`: `regex => replacement` pairs
     * applied to both renders before the comparison, after the built-in
     * CSRF / wire:snapshot / wire:id / nonce normalizers. Use them for markup
     * that changes on every request, such as random element IDs:
     *
     *     '/\bid="widget-[A-Za-z0-9]+"/' => 'id="widget-__RANDOM__"',
     *
     * An entry that is not a valid regex => string pair is skipped with a warning.
     */
    'parity_ignore_patterns' => [],

    /*
     * Built-in Blade component optimizer (compiled functions, bounded request
     * memoization, compile-time static folding with `@unblaze`).
     *
     * Runs in production with zero profiling overhead. Keeps Laravel's own
     * compiled view cache untouched so `view()` and `@include()` never break,
     * and coexists cleanly if `livewire/blaze` is installed for Flux UI.
     */
    'blade' => [
        'enabled' => env('PAGE_PERFORMANCE_BLADE_ENABLED', true),
        'optimize_echoes' => env('PAGE_PERFORMANCE_BLADE_OPTIMIZE_ECHOES', true),
        'fragment_cache' => env('PAGE_PERFORMANCE_BLADE_FRAGMENT_CACHE', true),
        'auto_vendor_anonymous' => false,
        'minify_whitespace' => false,
        'auto_safe_fold' => false,
        'promote_static_memo_to_fold' => false,
        'persistent_memo' => false,
        'persistent_memo_limit' => 1_024,
        'bundle_path' => base_path('bootstrap/cache/perf-blade-bundle.php'),
        'load_bundle_in_debug' => false,
        'watch_folded' => null,
        'debug' => env('PAGE_PERFORMANCE_DEBUG', false),
        'memo_limit' => 2_048,
        'strict_fold' => false,
        'paths' => [],
    ],

    /*
     * Opt-in repeated inline SVG sprite deduplication middleware settings
     * (`Olgun\PagePerformance\Http\Middleware\DeduplicateSvgIcons`).
     */
    'svg_sprite' => [
        'min_bytes' => 100,
        'min_occurrences' => 2,
    ],

    /*
     * Unified local/debug Blade + SQL + Memory flame-chart tracer settings
     * (active only when `blade.debug` or `PagePerformance::debug()` is enabled).
     */
    'trace' => [
        'path' => storage_path('perf-traces'),
        'max_files' => 100,
        'ttl_hours' => 24,
        'inject_widget' => true,
        'allow_in_production' => false,
    ],

    /*
     * Deterministic SEO, Core Web Vitals (LCP/INP/CLS), and DOM/Alpine HTML
     * checks during `perf:pages`. Runs only on full HTML documents (`<html`).
     */
    'audit_html' => true,

    /*
     * Per-check overrides for the HTML auditor (`label => bool`).
     * Example: `'missing-meta-description' => false` for an authenticated app.
     */
    'html_checks' => [],

    /*
     * Optional critical resources for the opt-in `AddPerformanceHints`
     * middleware (emits HTTP `Link: <...>; rel=preload` headers for Early Hints).
     *
     * Example:
     *   ['href' => '/fonts/inter.woff2', 'as' => 'font', 'type' => 'font/woff2', 'crossorigin' => true],
     */
    'preload' => [],

    /*
     * Opt-in: automatically extract LCP hero `<img>` (`fetchpriority="high"`),
     * critical stylesheets, and font preloads per route into HTTP `Link` Early
     * Hints headers inside `AddPerformanceHints` (cached once per route).
     */
    'auto_early_hints' => false,

    /*
     * External JS/CSS bundle budgets checked by `BundleBudgetAnalyzer` during
     * `perf:pages` (protects INP, TBT, and FCP/LCP).
     */
    'bundles' => [
        'max_js_gzip_kb' => 150,
        'max_js_raw_kb' => 400,
        'max_css_gzip_kb' => 50,
    ],

    /*
     * Opt-in sub-1 KB real-user Google Core Web Vitals collector (`@perfVitals`,
     * `POST /_perf/vitals`, and `php artisan perf:vitals` p75 report).
     */
    'vitals' => [
        'enabled' => (bool) env('PAGE_PERFORMANCE_VITALS_ENABLED', false),
        'endpoint' => '/_perf/vitals',
        'path' => storage_path('perf-vitals/vitals.jsonl'),
        'max_entries' => 5_000,
        // Beacons per minute per client IP on the public endpoint (0 = no limit).
        'throttle' => 60,
    ],

    /*
     * Optional path to the compiled Rust static auditor binary (`perf:audit`).
     * When null or absent, `perf:audit` uses the built-in pure PHP scanner.
     */
    'rust_auditor_bin' => env('PAGE_PERFORMANCE_RUST_BIN'),

    /*
     * A class that implements Olgun\PagePerformance\RequestFixture, or null.
     * Its setUp() makes the rows the requests need (a user, an API key) in a
     * transaction that is rolled back, and returns the values that a request
     * names as {fixture.key}. A body value that is only the placeholder keeps
     * the type of the value.
     */
    'fixture' => null,

    /*
     * Optional custom benchmark cases appended to `php artisan perf:benchmark`.
     * Each entry must be a class name implementing
     * `Olgun\PagePerformance\Benchmark\BenchmarkCase` (or an instance).
     */
    'benchmarks' => [],

];
