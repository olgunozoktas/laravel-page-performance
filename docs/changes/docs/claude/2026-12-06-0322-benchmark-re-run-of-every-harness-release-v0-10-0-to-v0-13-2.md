# Benchmark re-run of every harness release v0.10.0 to v0.13.2 in docs/benchmarks/2026-12-06

Date: 2026-12-06 03:22 +0200. Agent: claude.

- **What changed:** `docs/benchmarks/2026-12-06/` holds a benchmark of every `bin/benchmark` case (15 to 21 cases) on every release that has the harness (`v0.10.0` to `v0.13.2`): 5 rounds, raw JSON in `raw/r1/` to `raw/r5/`, and a report (`README.md`). The main README has a short table in section 1.
- **The command:** for each tag, in a separate copy of the tag with the same `vendor/`: `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 bin/benchmark --runs=7 --save=<file>`. Run all releases in a rotated order for each round.
- **When to run it:** after a release that changes a hot path, and only when `uptime` shows a 1-minute load under 14 (14 cores). This run was on a busy machine (load 8.6 to 22.2): run it again at a low load for exact numbers.
- **What it must never do:** never link `vendor/` into the copy (a link loads the repository's classes, not the tag's); never compare a release run without `-d opcache.file_update_protection=0` with one that has it; never report a difference under about 15% from a busy run as a speedup or a regression.
