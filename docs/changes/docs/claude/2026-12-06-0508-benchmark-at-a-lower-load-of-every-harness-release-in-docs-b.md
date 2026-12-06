# Benchmark at a lower load of every harness release in docs/benchmarks/2026-12-06-low-load

Date: 2026-12-06 05:08 +0200. Agent: claude.

- **What changed:** `docs/benchmarks/2026-12-06-low-load/` holds the benchmark of `docs/benchmarks/2026-12-06/` again (every `bin/benchmark` case of `v0.10.0` to `v0.13.2`), with each release started at a 1-minute load under 14: 5 rounds × 8 releases, raw JSON in `raw/r1/` to `raw/r5/`, the start load of each run in `load.log`, and a report (`README.md`) that compares it with the busy run. The main README, the first report and the CHANGELOG link to it.
- **The command:** for each tag, in a separate copy of the tag with the same `vendor/`: `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 bin/benchmark --runs=7 --save=<file>`. Before each run, wait until `sysctl -n vm.loadavg` shows a 1-minute load under the limit. From the release after `v0.13.2`, `perf:benchmark --wait-quiet --quiet-load=<limit>` does this wait for each case.
- **When to run it:** after a release that changes a hot path. A load under the core count (14) still gave 1.36x between the fastest and the slowest round; use a lower limit, for example 4.
- **What it must never do:** never link `vendor/` into the copy; never compare a run without `-d opcache.file_update_protection=0` with one that has it; never read a median of rounds that includes BUSY runs as the true cost (use the best round).
