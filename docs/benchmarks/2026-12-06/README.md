# Benchmark: `v0.10.0` → `v0.13.2` (2026-12-06)

This report compares the built-in `bin/benchmark` cases on every release that has the harness: `v0.10.0`, `v0.10.1`, `v0.11.0`, `v0.11.1`, `v0.12.0`, `v0.13.0`, `v0.13.1` and `v0.13.2`. Releases before `v0.10.0` have no `bin/benchmark`, so they are not in this report. Their published numbers are in the main README, section "Performance: Previous Versions vs Now".

## How it was measured

- Machine: Apple Silicon, 14 cores, macOS (Darwin 24.6.0). PHP 8.4.28 CLI.
- Each release ran from its git tag in a separate copy of the repository, with the same `vendor/` (the `composer.json` dependencies are the same for these tags; only the Pest constraint got wider).
- Command for each release:

  ```bash
  php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 bin/benchmark --runs=7 --save=<file>
  ```

  `opcache.file_update_protection=0` is given on the command line because only `v0.13.1` and later set it themselves. Without it, older releases are up to 9% slower for a reason that is not their code.
- Each run: 1 warmup and 7 measured runs; the `us/op` value of a run is the median of the 7.
- 5 rounds. Round 1 ran the releases one after the other (with `v0.13.2` first and again at the end as a control). Rounds 2 to 5 ran all 8 releases in a rotated order, so that a busy period of the machine does not always hit the same release. `v0.13.2` has 6 samples, the other releases have 5.
- Raw files: `raw/r1/` to `raw/r5/`, one JSON file for each release (`bin/benchmark` schema version 1). `raw/r1/v0.13.2-control.json` is the control run.
- Every case gave the same output hash in every release where the case exists, except the three cases in "Cases that do more work" below. All parity checks passed.

## Warning: the machine was busy

A second run at a lower load is in [`../2026-12-06-low-load/`](../2026-12-06-low-load/README.md). It confirms the best-round values of this report and the three speedups. It corrects `audit.php-code-rules` at `v0.11.1` (89.9 us, not 117.7 us), and it shows that the `query.eloquent-cache-explain` step at `v0.11.1` is probably real.

The 1-minute load was between 8.6 and 22.2 on 14 cores during the runs (from 03:11 to 03:19, +02:00). `bin/benchmark` marked 31 of the 41 runs as BUSY (a load of 14 or more at the start of the run): all runs of rounds 2 to 5, except `v0.13.2` in round 4. The two runs of `v0.13.2` in round 1, with the same code, differ by 27% to 63% (control drift). Over the 6 samples of `v0.13.2`, the slowest round is 1.5x to 1.7x slower than the fastest round.

Thus:

- **Read only large differences as real.** A difference under about 15% between two releases is in the noise.
- The "best round" table uses the lowest value of the 5 rounds. Load can only add time, so the lowest value is the nearest to the true cost. But the releases did not all get the same quiet period: in round 1, `v0.10.0` to `v0.12.0` and the first `v0.13.2` run started at a load of 8.6 to 10.3, and `v0.13.0`, `v0.13.1` and the `v0.13.2` control at a load of 13.0 to 14.0. The 1-minute load average follows the real load with a delay, so even the start load does not fully explain one slow run.
- The "median of rounds" table uses all rounds and is less sensitive to one quiet run, but it includes the load.
- To get exact numbers, run this benchmark again when `uptime` shows a load under 14.

## Result: best round (`us/op`, lower is better)

| Case | `v0.10.0` | `v0.10.1` | `v0.11.0` | `v0.11.1` | `v0.12.0` | `v0.13.0` | `v0.13.1` | `v0.13.2` | First → `v0.13.2` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `blade.leaf-static-slot` | 0.203 | 0.209 | 0.207 | 0.249 | 0.225 | 0.226 | 0.233 | 0.211 | 0.96x |
| `blade.self-closing-leaf` | 0.379 | 0.381 | 0.388 | 0.471 | 0.411 | 0.425 | 0.438 | 0.380 | 1.00x |
| `blade.card-class-merge` | 0.936 | 0.944 | 0.666 | 0.812 | 0.708 | 0.685 | 0.717 | **0.634** | **1.48x** |
| `blade.button-multikey-merge` | 1.624 | 1.624 | 1.373 | 1.625 | 1.406 | 1.500 | 1.600 | **1.332** | **1.22x** |
| `blade.memo-static` | 0.042 | 0.040 | 0.037 | 0.041 | 0.038 | 0.041 | 0.043 | 0.038 | 1.11x |
| `blade.memo-dynamic-scalar` | 0.096 | 0.096 | 0.096 | 0.115 | 0.103 | 0.105 | 0.116 | 0.096 | 1.00x |
| `blade.fold-dynamic-passthrough` | 0.767 | 0.557 | 0.317 | 0.375 | 0.332 | 0.342 | 0.374 | **0.306** | **2.51x** |
| `blade.attribute-bag-merge` | 2.953 | 3.010 | 3.030 | 3.412 | 3.141 | 3.264 | 3.953 | 2.987 | 0.99x |
| `blade.parent-flat-echoes` | — | — | 0.528 | 0.610 | 0.569 | 0.582 | 0.744 | 0.529 | 1.00x |
| `blade.fragment-cache-hit` | — | — | 1.456 | 1.634 | 1.499 | 1.597 | 1.956 | 1.548 | 0.94x |
| `blade.bound-attrs-leaf` | — | — | — | — | — | 2.000 | 2.195 | **1.790** | **1.12x** |
| `html.whitespace-compactor` | 313.2 | 315.5 | 313.9 | 383.1 | 341.9 | 327.1 | 406.9 | 313.3 | 1.00x |
| `html.svg-sprite-dedup` | 692.1 | 683.7 | 699.1 | 887.5 | 751.3 | 754.6 | 876.6 | 674.9 | 1.03x |
| `html.auditor` | 662.7 | 669.5 | 769.2 | 964.6 | 792.5 | 818.8 | 912.9 | 757.6 | 0.87x * |
| `html.cwv-early-hints-etag` | — | — | 25.6 | 31.8 | 25.8 | 27.1 | 29.7 | 25.1 | 1.02x |
| `query.digest-and-bottlenecks` | 147.4 | 150.3 | 150.0 | 190.2 | 152.6 | 172.0 | 179.4 | 150.7 | 0.98x |
| `query.eloquent-cache-explain` | — | — | 5.478 | 8.498 | 6.442 | 7.163 | 7.801 | 6.619 | 0.83x |
| `query.trace-recorder` | 1163.2 | 1172.6 | 1194.2 | 1514.6 | 1180.0 | 1278.2 | 1335.8 | 1202.2 | 0.97x |
| `report.page-report` | 491.7 | 492.3 | 755.0 | 1020.0 | 753.0 | 916.7 | 939.9 | 835.6 | 0.59x * |
| `audit.code-auditor` | 21.2 | 22.6 | 42.0 | 64.1 | 51.9 | 54.4 | 54.9 | 50.0 | 0.42x * |
| `audit.php-code-rules` | — | — | 59.4 | 117.7 | 90.4 | 98.2 | 97.7 | 89.4 | 0.66x * |

"First" is the first release that has the case (`v0.10.0`, `v0.11.0` or `v0.13.0`). A value over 1.00x means that `v0.13.2` is faster. A dash (—) means that the release does not have the case: `v0.11.0` added 5 cases (`parent-flat-echoes`, `fragment-cache-hit`, `cwv-early-hints-etag`, `eloquent-cache-explain`, `php-code-rules`) and `v0.13.0` added `blade.bound-attrs-leaf`. A star (*) marks a case that does more work in later releases (see below).

## Result: median of rounds (`us/op`, lower is better)

| Case | `v0.10.0` | `v0.10.1` | `v0.11.0` | `v0.11.1` | `v0.12.0` | `v0.13.0` | `v0.13.1` | `v0.13.2` | First → `v0.13.2` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `blade.leaf-static-slot` | 0.316 | 0.312 | 0.314 | 0.268 | 0.278 | 0.249 | 0.287 | 0.261 | 1.21x |
| `blade.self-closing-leaf` | 0.587 | 0.564 | 0.583 | 0.495 | 0.523 | 0.465 | 0.581 | 0.467 | 1.26x |
| `blade.card-class-merge` | 1.287 | 1.300 | 1.024 | 0.861 | 0.863 | 0.754 | 0.962 | 0.787 | 1.64x |
| `blade.button-multikey-merge` | 2.226 | 2.298 | 1.867 | 1.741 | 1.724 | 1.604 | 2.103 | 1.675 | 1.33x |
| `blade.memo-static` | 0.044 | 0.057 | 0.050 | 0.044 | 0.048 | 0.042 | 0.058 | 0.049 | 0.90x |
| `blade.memo-dynamic-scalar` | 0.120 | 0.144 | 0.127 | 0.115 | 0.121 | 0.110 | 0.144 | 0.121 | 0.99x |
| `blade.fold-dynamic-passthrough` | 1.008 | 0.834 | 0.443 | 0.380 | 0.378 | 0.364 | 0.469 | 0.397 | 2.54x |
| `blade.attribute-bag-merge` | 4.229 | 4.608 | 4.175 | 4.062 | 3.958 | 3.610 | 4.566 | 3.713 | 1.14x |
| `blade.parent-flat-echoes` | — | — | 0.734 | 0.691 | 0.693 | 0.642 | 0.814 | 0.661 | 1.11x |
| `blade.fragment-cache-hit` | — | — | 1.957 | 1.845 | 2.080 | 1.798 | 2.196 | 1.731 | 1.13x |
| `blade.bound-attrs-leaf` | — | — | — | — | — | 2.187 | 2.803 | 2.300 | 0.95x |
| `html.whitespace-compactor` | 438.9 | 439.3 | 402.6 | 410.1 | 493.1 | 402.6 | 484.9 | 385.7 | 1.14x |
| `html.svg-sprite-dedup` | 962.2 | 957.4 | 911.5 | 929.5 | 1069.2 | 940.3 | 1040.7 | 914.2 | 1.05x |
| `html.auditor` | 919.0 | 916.0 | 979.2 | 984.5 | 1158.8 | 991.4 | 1049.8 | 1053.4 | 0.87x * |
| `html.cwv-early-hints-etag` | — | — | 31.6 | 35.9 | 36.1 | 32.8 | 34.2 | 35.7 | 0.89x |
| `query.digest-and-bottlenecks` | 226.9 | 219.9 | 191.1 | 210.2 | 216.7 | 192.7 | 205.7 | 210.5 | 1.08x |
| `query.eloquent-cache-explain` | — | — | 7.073 | 8.962 | 8.983 | 8.442 | 8.409 | 9.353 | 0.76x |
| `query.trace-recorder` | 1804.2 | 1700.0 | 1533.6 | 1553.4 | 1609.6 | 1509.0 | 1508.2 | 1724.1 | 1.05x |
| `report.page-report` | 683.6 | 691.7 | 989.1 | 1042.2 | 971.3 | 1063.8 | 1083.0 | 1218.5 | 0.56x * |
| `audit.code-auditor` | 29.7 | 31.1 | 56.2 | 70.4 | 65.6 | 63.8 | 63.0 | 74.1 | 0.40x * |
| `audit.php-code-rules` | — | — | 82.8 | 125.6 | 109.9 | 107.9 | 108.4 | 132.7 | 0.62x * |

## What changed

### Real speedups (large enough to be above the noise in both tables)

| Case | `v0.10.0` → `v0.13.2` (best round) | Where it came from |
|---|---:|---|
| `blade.fold-dynamic-passthrough` | 0.767 → 0.306 us (**2.51x**) | `v0.10.1`: the fold placeholder engine emits `BladeEscaper::callablePhp()` (0.767 → 0.557). `v0.11.0`: parent `{{ }}` echoes go through `EncodedHtmlEscaper` (0.557 → 0.317). |
| `blade.card-class-merge` | 0.936 → 0.634 us (**1.48x**) | `v0.11.0`: parent slot echo skips the Laravel 13 `EncodedHtmlString` allocation (0.936 → 0.666). `v0.13.0`: call-site sanitization of bound non-prop attributes. |
| `blade.button-multikey-merge` | 1.624 → 1.332 us (**1.22x**) | `v0.11.0`: parent echo path (1.624 → 1.373). |
| `blade.bound-attrs-leaf` | 2.000 → 1.790 us (`v0.13.0` → `v0.13.2`, 1.12x) | Near the noise. The `v0.13.0` CHANGELOG measured 1.952 → 1.856 us for the call-site sanitization, which is in `v0.13.0` itself. |

### No change (inside the noise)

`blade.leaf-static-slot`, `blade.self-closing-leaf`, `blade.memo-static`, `blade.memo-dynamic-scalar`, `blade.attribute-bag-merge`, `blade.parent-flat-echoes`, `blade.fragment-cache-hit`, `html.whitespace-compactor`, `html.svg-sprite-dedup`, `html.cwv-early-hints-etag`, `query.digest-and-bottlenecks` and `query.trace-recorder` are the same in `v0.13.2` as in the first release that has them (best round: 0.94x to 1.11x).

The `v0.12.0` memo change (one store lookup for a memo hit, 1.20x to 1.23x in the `v0.12.0` CHANGELOG) does not show here: the memo cases take 38 to 120 ns and their spread inside one run is often 15% to 40%, so this machine at this load cannot resolve it.

### Cases that do more work (*)

These cases are slower because the code does more checks in later releases. It is not the same work, so the ratio is not a regression of the same code path.

| Case | Change | Cause |
|---|---|---|
| `audit.code-auditor` | 21.2 → 42.0 us at `v0.11.0`, 50.0 us at `v0.13.2` | `v0.11.0` added the 7 plain-PHP rules (`PhpCodeRules`) to the PHP auditor. The output hash changed (`532841` → `89023d`): more findings. |
| `audit.php-code-rules` | 59.4 → 117.7 us at `v0.11.1`, 89.4 us at `v0.13.2` | `v0.11.1` made the rules more precise (semi-reserved names, `do ... while`, braceless loops, batched chunk writes). Same output hash. |
| `report.page-report` | 491.7 → 755.0 us at `v0.11.0`, 835.6 us at `v0.13.2` | `v0.11.0` added two extractors (`BundleFindingExtractor`, `EloquentAndCacheFindingExtractor`) to the report pipeline. Same output hash, but every page goes through more extractors. |
| `html.auditor` | 662.7 → 769.2 us at `v0.11.0`, 757.6 us at `v0.13.2` | `v0.11.0` added `LcpAndClsExtendedCheck`. The output hash changed (`ebed14` → `3735df`): more findings. |

`query.eloquent-cache-explain` (5.478 → 6.619 us best round, 7.073 → 9.353 us median) has the same output hash in all releases. `v0.11.1` (table-scoped `EXPLAIN` index advisor) and `v0.13.0` (`SMALL-TABLE-SCAN`, `ExplainTableCatalog`) added logic on this path. The difference is near the noise, so this report does not call it a regression; a run at a low load must confirm or reject it.

Note: the `v0.13.0` speedup of `perf:audit` through the Rust binary (30.6 ms against 509.3 ms on a 2,773-file application) is not in these cases. `audit.code-auditor` and `audit.php-code-rules` measure the PHP auditor only.

## Comparison with the published older numbers

The main README has head-to-head numbers for `v0.10.0` (2026-12-02) and `v0.11.0` (2026-12-03). The cases below have the same workload (same renders and the same output size). The published values are CPU ms for all renders; this table divides them by the render count.

| Workload | Release | Published (us/op) | This run, best round (us/op) | Difference |
|---|---|---:|---:|---:|
| Paired leaf `@props` + static slot (5k) | `v0.10.0` | 1.101 ms / 5,000 = 0.220 | 0.203 | -8% |
| Paired card + single-key class merge (5k) | `v0.10.0` | 4.866 ms / 5,000 = 0.973 | 0.936 | -4% |
| Paired button + multi-key `merge` (5k) | `v0.10.0` | 7.645 ms / 5,000 = 1.529 | 1.624 | +6% |
| Paired card + single-key class merge (5k) | `v0.11.0` | 3.640 ms / 5,000 = 0.728 | 0.666 | -9% |
| Flat zero-component view (2,000 rows) | `v0.11.0` | 1.270 ms / 2,000 = 0.635 | 0.528 | -17% |
| `@perfCache` L1 fragment hit (2,000 hits) | `v0.11.0` | 3.154 ms / 2,000 = 1.577 | 1.456 | -8% |

The best-round values are within 9% of the published values, except the flat view (-17%). The older numbers stay valid; this run does not contradict them.

`PageReport` in the main README (30 pages × 50, 62.0 to 76.3 ms) is a different workload from `report.page-report`, so it is not in this table.
