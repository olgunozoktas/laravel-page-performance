# Defects, Static Rules, CI Gates, and Honest Limits

Read this file when diagnosing a specific finding, configuring CI gates, or verifying tool limits.

## Page and HTML defect table

| Label | Trigger rule | Fix direction |
|---|---|---|
| `repeated-query` | Identical SQL and bindings ran `>= 2` times. | Memoize in memory or use Livewire `#[Computed]`. |
| `n-plus-one` | Same normalized SQL (`in (?,?)` collapsed to `in (?)`) ran `>= 5` distinct binding sets. | Eager load with `with()` or batch queries. |
| `vendor-bound` | Outbound Laravel HTTP call ran inside a render. | Move behind a queue job, cache, or authorized `#[Lazy]` component. |
| `payload-heavy` | Compressed `wire` response `>= 100 KB`. | Paginate or trim payload; judge compressed bytes, not raw HTML. |
| `snapshot-heavy` | Livewire snapshot `>= 4 KB` or `>= 3%` of response. | Run `perf:pages --snapshot-breakdown`; move bloated public properties to `#[Computed]` (`#[Locked]` does not strip them). |
| `child-heavy` | One child Livewire component took `>= 25%` of its parent render. | Optimize the named child component. |
| `livewire-lazy-candidate` (characteristic) | A nested child took `>= 25%` of its parent render and `>= livewire_lazy.min_ms` (default `20`). | If the first paint does not need it, try `<livewire:name lazy />` or `#[Lazy]` with a same-height placeholder; else add its name to `page-performance.livewire_lazy.ignore`. |
| `query-heavy` / `unbudgeted` | Over budget or missing budget/exemption reason. | Reduce queries or record a dated budget with `why`. |
| `missing-html-lang`, `missing-title`, `missing-meta-description`, `missing-h1`, `multiple-h1`, `image-missing-alt` | Deterministic SEO defects on full `<html` documents. | Fix in layout/view, or disable inapplicable checks in `page-performance.html_checks`. |
| `render-blocking-script`, `font-preload-no-crossorigin`, `image-missing-dimensions`, `lcp-lazy-conflict`, `excess-high-priority`, `duplicate-alpine` | Core Web Vitals (LCP/CLS/INP) and duplicate Alpine runtime defects. | Defer scripts, add `crossorigin` to font preloads, add `width`/`height`, never pair `loading="lazy"` with `fetchpriority="high"`, and load Alpine once. |

## 29 static `perf:audit` rules (100% PHP and Rust `v0.3.0` parity)

- **Blade (`blade`, 7):** `blade-unsafe-fold`, `blade-app-prop`, `blade-aware-in-comment`, `blade-component-in-loop`, `blade-class-component`, `blade-inline-svg-in-loop`, `blade-fold-conditional-slot`.
- **Livewire (`livewire`, 9):** `lw-foreach-no-key`, `lw-model-property`, `lw-unbounded-array`, `lw-cached-computed-no-key`, `lw-live-text-input`, `lw-poll-no-interval`, `livewire-unkeyed-loop`, `eloquent-select-star-livewire`, `livewire-render-queries`.
- **Alpine (`alpine`, 3):** `alpine-blade-interpolation`, `alpine-x-for-no-key`, `alpine-unthrottled-scroll-resize`.
- **Core Web Vitals (`cwv`, 3):** `cwv-render-blocking-script`, `cwv-lcp-lazy-conflict`, `cwv-font-preload-no-crossorigin`.
- **Plain PHP (`database`, `cache`, `network`, `config`, `queue`, 7):** `php-query-in-loop`, `php-cache-in-loop`, `php-http-in-loop`, `php-unbounded-get`, `php-collection-count`, `php-env-outside-config`, `php-job-missing-without-relations`. From `perf-audit` `v0.3.0` the Rust binary runs them natively; an older binary gets a second PHP pass.

## Deterministic CI baseline contract (`--save-baseline` / `--compare`)

- Strict `0` regression tolerance: `queries`, `duplicates`, `n_plus_one`, `html_defects`, `blade_unoptimized`.
- Byte tolerance (`--byte-tolerance=5`, minimum `+256 B` floor): `wire_bytes`, `snapshot_bytes`.
- Never compared in CI: wall milliseconds, database milliseconds, peak memory.

## Blade parity and session guard checks (`perf:blade-parity`, `page-performance.guard`)

- `php artisan perf:blade-parity <urls...> [--as=] [--host=] [--ignore-whitespace] [--json]` renders each URL twice in-process (optimizer OFF vs ON), clears compiled views plus `Component::flushCache()` and the view finder cache between passes, normalizes volatile tokens (`_token`, `csrf-token`, `wire:snapshot`, `wire:id`, `nonce`), and prints the exact byte offset, line number, and excerpt of the first mismatch (exit `0` when all match, `1` on any diff). Refuses to run in production.
- `page-performance.guard` (default `'web'`, env `PAGE_PERFORMANCE_GUARD`) pins `--as=` session writes to `Auth::guard($guard)->getName()` and resets `Auth::shouldUse($defaultGuard)` plus `Auth::forgetGuards()` between pages so token-guard API routes (`RequestGuard`) measured earlier never break subsequent web pages.

## Honest limits

1. **Per-component Livewire phase timing is local-only:** Livewire gates its `profile` event on `app.debug`. Snapshot byte size works in every environment.
2. **`vendor-bound` tracks Laravel's HTTP client only:** raw cURL or direct Guzzle SDK calls do not appear; a finding is proof, silence is not.
3. **CLI OPcache and machine load affect times:** run `php -d opcache.enable_cli=1` when 1-minute load is below core count. Query counts and byte sizes stay exact under any load.
4. **Parameterized routes need explicit values:** set `page-performance.parameters` or pass `--param=route.name:param=value` so missing rows do not fake 3 ms 404 wins.
5. **No production writes:** `perf:pages` sweeps GET routes only and refuses production; `perf:requests` rolls back transactions and blocks stray HTTP calls.
