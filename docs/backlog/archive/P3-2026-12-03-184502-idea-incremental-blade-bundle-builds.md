# Incremental Builds For The Single-File Blade Bundle (`perf:blade:warm`)

Created: 2026-12-03 18:45:02
Priority: **P3** (it speeds up a deploy step, not a request; the gain is an estimate)
GitHub Issue: [#73](https://github.com/olgunozoktas/laravel-page-performance/issues/73)
Archived: 2026-12-03 — not planned: a full warm of 500 components takes about 0.3 s, far under the item's own bar of a few seconds (see Measurement).
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: measured 2026-12-03 23:53+03:00 (PHP 8.4.28, opcache on): `perf:blade:warm` of 500 anonymous components, each run in a fresh PHP process: cold 313-355 ms compile time (361-434 ms for the command), after one changed component 301-375 ms (354-463 ms). The incremental build could save at most about 0.35 s per deploy; the item's bar is a few seconds.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `perf:blade:warm` (`src/Console/WarmBladeCache.php`) compiles every optimized component and writes one OPcache bundle (`src/Blade/BladeBundleCompiler.php`).
- Each run compiles and wraps all components again, also when only one input changed.
- A code review on 2026-12-03 estimated 498 fewer wraps on a warm of 500 components with two changed inputs. That number is an estimate, not a measurement.
- `BladeBundleCompiler.php` is an adapter file: it differs on purpose from the copy in `laravel-blade-optimizer` (`bin/sync-blade-optimizer` never compares it). A change here needs the same change there by hand.

## Context and token budget

- Required context: `src/Blade/BladeBundleCompiler.php`, `src/Console/WarmBladeCache.php`, `tests/Feature/BladeBundleAndOptimizationTest.php`
- Excluded context: the runtime render path (`src/Blade/BladeRuntime.php`) and the sweep: the bundle is built at deploy time.
- Estimated context pack: approximately 2.6k tokens for the two source files, UTF-8 bytes / 4 (10,429 bytes measured 2026-12-03), plus the test file.
- Estimated delivery budget: M, 30k–80k total tokens over 2–3 loop cycles.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] **Measure first.** Time a cold and a one-change `perf:blade:warm` run, and write both numbers into this file's `Need:` line.
- [ ] **Key each compiled artifact** by the component's resolved path, its content hash, its dependencies, the framework and package versions, and the Blade settings (`BladeConfig` rules).
- [ ] **Reuse an artifact** whose key did not change; compile only the changed ones.
- [x] **Publish the bundle atomically** (write a new file, then rename), so a worker never loads a half-written bundle. Already true: `BladeBundleCompiler::compile()` writes `<bundle>.<pid>.tmp` and renames it.
- [ ] **Make the same change** in `laravel-blade-optimizer`'s adapter copy (`src/Blade/BladeBundleCompiler.php`, command `blade:warm`), or record why not.

## Acceptance

- `vendor/bin/pest tests/Feature/IncrementalBladeBundleTest.php` passes. It proves: a second warm with no change compiles 0 components; a changed component recompiles only itself and its dependents; a changed package version or Blade setting recompiles all; the bundle output is byte-equal to a cold build.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- The owner sees: the cold and incremental `perf:blade:warm` times in the PR.

## Tradeoffs & risks

- A missed key input serves stale compiled code after a deploy. When in doubt, a key input must be included.
- A key store on disk adds one more file to deploy and clear: `php artisan view:clear` must also clear it.

## How to work on this

Start with the measurement in [`docs/backlog/P3-2026-12-03-184502-idea-incremental-blade-bundle-builds.md`](P3-2026-12-03-184502-idea-incremental-blade-bundle-builds.md). If the warm is fast already, archive this file with the number. Else plan it with `/backlog-plan` (size M): key first, reuse second, atomic publish third. Run only the new test file: `vendor/bin/pest tests/Feature/IncrementalBladeBundleTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files.

## Measurement (2026-12-03, the reason for the archive)

- Method: 500 generated anonymous components (each: `@props` with 4 keys, an `@php` line, an attribute merge, `@if`, `@foreach`, `@isset($slot)`, a translated footer; 2,043 KB bundle) under one optimized path. Each run is a fresh PHP process that boots Testbench and calls `perf:blade:warm --path=<dir> --output=<file>`; the time is the command's own `Compiled ... in N ms` value and the wall time of the `Artisan::call()`.
- Run: PHP 8.4.28, `opcache.enable_cli=1`, `opcache.file_update_protection=0`. 3 cold runs, then one component changed, then 3 more runs.
- Result: cold 322, 355, 313 ms compile time (434, 406, 361 ms command); after one change 301, 317, 375 ms (354, 368, 463 ms). About 0.65 ms per component, so even 2,000 components take about 1.3 s.
- A key store would add a file to deploy and to clear, and a missed key input would serve stale compiled code. For at most about 0.35 s per deploy of 500 components, that risk is not worth it.
- Decision: archive, as the item's own rule says ("If the warm is fast already, archive this file with the number"). No code changed.
