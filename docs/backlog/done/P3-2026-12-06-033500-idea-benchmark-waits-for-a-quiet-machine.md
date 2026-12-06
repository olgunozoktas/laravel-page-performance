# `perf:benchmark` Waits For A Quiet Machine Before Each Case

Created: 2026-12-06 03:35:00
Priority: **P3** (it makes a measurement more reliable; it changes no runtime path of an application)
GitHub Issue: [#103](https://github.com/olgunozoktas/laravel-page-performance/issues/103)
Done: 2026-12-06 — `perf:benchmark --wait-quiet`, `--quiet-load`, `--wait-timeout`, `load_at_start` and `meta.quiet_wait` (branch `feat/benchmark-wait-quiet`, CHANGELOG `Unreleased`).
Tags: idea, go, back-end
Approved: 2026-12-06 — "okay do them"
Group: Benchmark harness
Need: measured 2026-12-06 03:11 to 03:19 (+02:00) with `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 bin/benchmark --runs=7 --save=<file>` on each tag from `v0.10.0` to `v0.13.2` (5 rounds, `docs/benchmarks/2026-12-06/`): the 1-minute load was 8.6 to 22.2 on 14 cores, 31 of the 41 runs got the BUSY warning, two runs of the same `v0.13.2` code differed by 27% to 63%, and over 6 runs of `v0.13.2` the slowest round was 1.5x to 1.7x slower than the fastest. Thus only a difference over about 15% could be read as real. The spread inside one run at a low load (round 1) was mostly 2% to 10%.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `BenchmarkRunner::captureMeta()` reads `LoadState` once at the start of a run and writes `load_warning` into the JSON `meta`. It warns, but it does not wait, and it does not record the load for each case.
- A run of all suites takes 3 to 10 seconds, so the load can change between the first and the last case. A busy period hits some cases and not others.
- A comparison of releases (as in `docs/benchmarks/2026-12-06/`) needs many runs; each busy run adds noise that hides changes under about 15%.

## Context and token budget

- Required context: `src/Benchmark/BenchmarkRunner.php`, `src/LoadState.php`, `bin/benchmark`, `src/Console/` (the `perf:benchmark` command), `src/Benchmark/Reporters/JsonBenchmarkReporter.php`.
- Excluded context: the Blade compiler, the audit rules, the HTTP middleware.
- Estimated delivery budget: S, 15k-40k total tokens in 1 loop cycle.
- Measured usage: Unknown until execution.

## Items

- [x] **`--wait-quiet`** on `bin/benchmark` and `perf:benchmark`: before each case, wait until the 1-minute load is at most `--quiet-load` (default: the number of cores, the same limit as the BUSY warning), at most `--wait-timeout` seconds (default 120). After the timeout, run the case and keep the warning. (A separate `--quiet-load` option, because a Laravel option with an optional value cannot tell `--wait-quiet` from no option.)
- [x] **Record the load for each case** in the JSON result (`load_at_start`), so that a report can drop or mark the cases that ran on a busy machine.
- [x] **Document** the option in `README.md` (Commands and the benchmark paragraph) and in `docs/ARCHITECTURE.md`. The package's agent skill does not mention `perf:benchmark`, so it has no change.

## Acceptance

- `vendor/bin/pest tests/Feature/BenchmarkWaitQuietTest.php` passes (Feature, because one test calls `perf:benchmark` in the Testbench application). It proves: with a fake load over the limit, the runner waits and then runs; after the timeout, it runs and keeps the warning; each result has `load_at_start`; without the option, nothing waits.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- The owner sees: a release comparison at a load of 15 or more takes longer, but two runs of the same code differ by less than 10%.

## Tradeoffs & risks

- A machine that is never quiet makes the run wait up to the timeout for each case: the timeout must stay short, and the option is off by default.
- The 1-minute load average follows the real load with a delay, so a wait cannot remove all noise. Many rounds in a rotated order are still necessary for a release comparison.

## How to work

- Read the Need line again before the go: measure the spread once more at a low load to confirm the 15% noise band.
