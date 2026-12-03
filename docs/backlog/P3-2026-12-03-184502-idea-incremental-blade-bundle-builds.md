# Incremental Builds For The Single-File Blade Bundle (`perf:blade:warm`)

Created: 2026-12-03 18:45:02
Priority: **P3** (it speeds up a deploy step, not a request; the gain is an estimate)
GitHub Issue: [#73](https://github.com/olgunozoktas/laravel-page-performance/issues/73)
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: not measured: time `php artisan perf:blade:warm` twice on an application with many anonymous components, once cold and once after one component changed; the idea is worth it when the second run takes more than a few seconds.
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
- [ ] **Publish the bundle atomically** (write a new file, then rename), so a worker never loads a half-written bundle.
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
