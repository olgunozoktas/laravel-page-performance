# perf:benchmark --wait-quiet waits for a quiet machine before each case

Date: 2026-12-06 03:38 +0200. Agent: claude.

- **What changed:** `perf:benchmark` and `bin/benchmark` have `--wait-quiet`, `--quiet-load=<load>` and `--wait-timeout=<seconds>` (`src/Benchmark/QuietMachineWait.php`, `BenchmarkRunner`, `RunBenchmarks`). Each result has `load_at_start`; with the option, `meta.quiet_wait` has `limit`, `timeout_seconds`, `waited_seconds` and `timed_out`. Closes #103.
- **The command:** `php -d opcache.enable_cli=1 bin/benchmark --runs=7 --wait-quiet --save=<file>` (or `artisan perf:benchmark --wait-quiet` in an application).
- **When to run it:** for a comparison of two versions when `uptime` shows a 1-minute load near or over the core count.
- **What it must never do:** never wait longer than `--wait-timeout` before one case; never wait without `--wait-quiet`; never hide a case that timed out (the output and `meta.quiet_wait.timed_out` name it).
