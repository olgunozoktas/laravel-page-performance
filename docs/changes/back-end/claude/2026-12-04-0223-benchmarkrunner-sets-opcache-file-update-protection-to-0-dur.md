# BenchmarkRunner sets opcache.file_update_protection to 0 during a run and puts the old value back

Date: 2026-12-04 02:23 +0300. Agent: claude.

- **What changed:** `BenchmarkRunner::run()` sets `opcache.file_update_protection` to `0` before the first case and
  puts the old value back in a `finally` block. The baseline `meta` records the value as
  `opcache_file_update_protection`. With the PHP default (2 seconds), OPcache does not cache a view compiled in the
  last 2 seconds, so the Blade suite was slower by up to 9% (`blade.button-multikey-merge`) without the flag, and an
  A/B comparison of two runs with different values showed a false difference.
- **The command:** `php -d opcache.enable_cli=1 bin/benchmark --suite=blade` (in the package) or
  `php -d opcache.enable_cli=1 artisan perf:benchmark` (in an application). No `-d opcache.file_update_protection=0`
  flag is needed.
- **When to run it:** for each benchmark run and each `--save` / `--compare` A/B comparison.
- **What it must never do:** change the value outside the run, or leave the value at `0` after the run, also when a
  case throws.
