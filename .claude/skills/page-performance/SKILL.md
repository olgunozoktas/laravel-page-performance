---
name: page-performance
description: "Use for Laravel speed, queries, Livewire, SEO, CWV: perf:pages, perf:requests, perf:audit, perf:blade-plan, perf:blade-parity, perf:trace, /_perf/profiler."
---

# Laravel Page Performance

Measure first before changing code. Guessing from source wastes time on micro-optimizations while missing real query or payload defects.

Install `olgunozoktas/laravel-page-performance` in `require-dev` for profiling and static auditing. Install `olgunozoktas/laravel-blade-optimizer` in `require` for production Blade and HTML optimization once the repository is public or configured in `composer.json`; until then, standalone `laravel-page-performance` runs the identical Blade optimizer runtime. Both integrate automatically via `ExternalBladeBridge`.

## 1. Run deterministic sweeps and static audits

```bash
php -d opcache.enable_cli=1 artisan perf:pages              # all known GET routes
php -d opcache.enable_cli=1 artisan perf:pages --only=home  # filter by route name
php artisan perf:pages --snapshot-breakdown                 # Livewire property byte sizes (no values)
php artisan perf:pages --save-baseline=perf-baseline.json   # record deterministic CI baseline
php artisan perf:pages --compare=perf-baseline.json --byte-tolerance=5
php artisan perf:requests                                   # POST/API mutations (rolled back)
php artisan perf:blade-parity / /dashboard --as=me@example.com
php artisan perf:audit                                      # 22 Blade/Livewire/Alpine/CWV rules
php artisan perf:audit --changed                            # git-modified files only
php artisan perf:blade-plan --detail                        # classify fold / memo / compile / exclude
```

- Check the command exit code before acting (`0` = passed/measured; `1` = regression, parity diff, or error findings; `2` = nothing measured or bad usage).
- Always run `php -d opcache.enable_cli=1` on a quiet machine (`uptime` load below CPU core count) before acting on millisecond columns.
- Run `perf:blade-parity` on representative public and signed-in routes before turning on the Blade compile tier. Strict byte-for-byte mode is the default; add `--ignore-whitespace` only when whitespace compaction is enabled.
- Set `page-performance.guard` (default `'web'`, env `PAGE_PERFORMANCE_GUARD`) to the app's session guard when signing in with `--as=`. `SessionGuardHelper` resolves the session key from that guard and resets `Auth::forgetGuards()` between pages so token-guard API routes never break later web pages.
- Build the optional zero-dependency Rust engine (`bash vendor/olgunozoktas/laravel-page-performance/bin/build-rust.sh`) for large repositories: `27.54 ms` vs `262.46 ms` PHP (`9.5x`) on 3,178 files and `12.28 ms` vs `185.36 ms` PHP (`15.1x`) on 628 components with 0 diffs (measured 2026-12-01). From `v0.3.0` the binary also runs the 7 plain-PHP rules: `perf:audit` took `30.6 ms` instead of `509.3 ms` on 2,773 files (measured 2026-12-04).

Read [references/defects-and-gates.md](references/defects-and-gates.md) for the complete defect vocabulary, 22 static rules, CI baseline rules, and honest limits.

## 2. Separate Defects from Characteristics

- **Defects must reach zero:** `repeated-query`, `n-plus-one`, `vendor-bound`, `payload-heavy`, `snapshot-heavy`, `child-heavy`, `query-heavy`, `unbudgeted`, plus SEO and CWV HTML defects.
- **Characteristics explain cost; do not force them to zero:** `db-bound`, `livewire-bound`, `livewire-lazy-candidate`, `noisy-measurement`, `uncacheable` (with per-session state), `missing-canonical`, `large-dom`, `alpine-data-heavy`, `inline-svg-bloat`, `inline-script-heavy`.
- Measure the target before and after every optimization. Judge page weight by compressed `wire` bytes, not uncompressed `html` bytes.

## 3. Avoid two dangerous "fixes"

### `uncacheable` while the response carries a per-session token

Leave `Cache-Control: no-store` unchanged while the finding reports a CSRF token, session cookie, or Livewire snapshot. Removing `no-store` serves one visitor's session token or Livewire checksum to another visitor through a CDN.

### Moving a slow read into a `#[Lazy]` Livewire component

A Livewire update posts to `/livewire/update` and skips route-level `permission:` or custom gate middleware. Authorize inside both `mount()` and `render()` of the Livewire component. When testing a `#[Lazy]` component, trigger `__lazyLoad` before asserting `403` because `Livewire::test()` renders only the placeholder.

## 4. Inspect live component + SQL + RAM traces locally

Enable local tracing only in non-production environments via `PagePerformance::debug()` or `PAGE_PERFORMANCE_DEBUG=true`:

```bash
php artisan perf:trace:list
php artisan perf:trace:show --tree
php artisan perf:trace:clear
```

Open `/_perf/profiler` in local development to inspect the hierarchical Blade + SQL + memory flame chart. Keep `allow_in_production` set to `false`.

## 5. Gate CI on deterministic counters only

- Use `perf:pages --compare=<baseline> --byte-tolerance=5` or `config/page-performance.php` `budgets`.
- Assert only deterministic counters (`queries`, `duplicates`, `n_plus_one`, `html_defects`, `blade_unoptimized`, `wire_bytes`, `snapshot_bytes`).
- Never assert wall milliseconds or memory in CI; record `measured` date and `why` beside every budget instead.
