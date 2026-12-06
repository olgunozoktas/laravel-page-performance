# Benchmark at a lower load: `v0.10.0` → `v0.13.2` (2026-12-06)

This report runs the benchmark of [`docs/benchmarks/2026-12-06/`](../2026-12-06/README.md) again, at a lower load. The first run had a 1-minute load of 8.6 to 22.2 on 14 cores, and `bin/benchmark` marked 31 of its 41 runs as BUSY. This run started each release only when the 1-minute load was under 14. The cases, the releases and the command are the same.

## How it was measured

- Machine: Apple Silicon, 14 cores, macOS (Darwin 24.6.0). PHP 8.4.28 CLI. The same machine as the first run.
- Each release ran from its git tag in a separate copy of the repository, with the same `vendor/`.
- Command for each release:

  ```bash
  php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 bin/benchmark --runs=7 --save=<file>
  ```

- Each run: 1 warmup and 7 measured runs; the `us/op` value of a run is the median of the 7.
- 5 rounds × 8 releases = 40 runs, in a rotated order (round 1 starts with `v0.10.0`, round 2 with `v0.11.0`, and so on). Each release has 5 samples. There is no control run in this report.
- Before each run, a shell loop read `sysctl -n vm.loadavg` every 20 s and started the run only when the 1-minute load was under 14 (it waited up to 15 minutes; no run had to wait that long). `load.log` has the start load of each run.
- Raw files: `raw/r1/` to `raw/r5/`, one JSON file for each release (`bin/benchmark` schema version 1).
- Every case gave the same output hash as in the first run, for each release. All parity checks passed.

## Warning: the machine was quieter, not quiet

The runs were from 04:46 to 05:06 (+02:00). The shell loop read a start load of 10.8 to 13.9 for every run. But the load moved between that read and the start of `bin/benchmark`: `bin/benchmark` marked 9 of the 40 runs as BUSY (a load of 14.2 to 16.2 at its start). The first run had 31 BUSY runs of 41.

A load of 11 to 14 on 14 cores is still a heavy load. The noise fell, but not by much:

- The slowest round of a release is 1.13x to 1.75x the fastest round (median over all cases and releases: 1.36x). In the first run it was 1.10x to 1.91x (median: 1.49x).
- `v0.10.1` has a best round that is 5% to 10% slower than its neighbours in 5 cases (`blade.attribute-bag-merge`, `html.whitespace-compactor`, `html.svg-sprite-dedup`, `query.digest-and-bottlenecks`, `query.trace-recorder`). `v0.10.1` changed only the fold placeholder engine, and the first run does not show these differences. Thus, even here, a difference of about 10% between two releases can be noise.

Read only large differences, or differences that both runs show, as real.

## Result: best round (`us/op`, lower is better)

| Case | `v0.10.0` | `v0.10.1` | `v0.11.0` | `v0.11.1` | `v0.12.0` | `v0.13.0` | `v0.13.1` | `v0.13.2` | First → `v0.13.2` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `blade.leaf-static-slot` | 0.212 | 0.215 | 0.213 | 0.210 | 0.204 | 0.209 | 0.207 | 0.210 | 1.01x |
| `blade.self-closing-leaf` | 0.391 | 0.390 | 0.383 | 0.377 | 0.381 | 0.385 | 0.352 | 0.380 | 1.03x |
| `blade.card-class-merge` | 0.929 | 0.920 | 0.657 | 0.663 | 0.659 | 0.641 | 0.630 | **0.633** | **1.47x** |
| `blade.button-multikey-merge` | 1.654 | 1.663 | 1.374 | 1.356 | 1.340 | 1.341 | 1.355 | **1.350** | **1.23x** |
| `blade.memo-static` | 0.035 | 0.040 | 0.036 | 0.034 | 0.036 | 0.035 | 0.036 | 0.039 | 0.90x |
| `blade.memo-dynamic-scalar` | 0.092 | 0.096 | 0.095 | 0.092 | 0.094 | 0.094 | 0.093 | 0.096 | 0.96x |
| `blade.fold-dynamic-passthrough` | 0.756 | 0.572 | 0.312 | 0.308 | 0.309 | 0.305 | 0.308 | **0.304** | **2.49x** |
| `blade.attribute-bag-merge` | 3.016 | 3.304 | 3.022 | 2.998 | 2.988 | 2.992 | 3.010 | 2.993 | 1.01x |
| `blade.parent-flat-echoes` | — | — | 0.536 | 0.529 | 0.541 | 0.532 | 0.545 | 0.524 | 1.02x |
| `blade.fragment-cache-hit` | — | — | 1.469 | 1.451 | 1.419 | 1.430 | 1.393 | 1.438 | 1.02x |
| `blade.bound-attrs-leaf` | — | — | — | — | — | 1.799 | 1.820 | 1.798 | 1.00x |
| `html.whitespace-compactor` | 323.5 | 346.4 | 320.2 | 313.6 | 313.8 | 311.7 | 314.2 | 313.0 | 1.03x |
| `html.svg-sprite-dedup` | 705.1 | 749.8 | 678.9 | 701.9 | 680.8 | 683.2 | 690.7 | 687.0 | 1.03x |
| `html.auditor` | 679.1 | 722.3 | 747.7 | 750.6 | 748.5 | 760.6 | 754.5 | 761.0 | 0.89x * |
| `html.cwv-early-hints-etag` | — | — | 24.6 | 25.0 | 24.7 | 25.2 | 24.8 | 24.7 | 0.99x |
| `query.digest-and-bottlenecks` | 158.7 | 164.8 | 148.6 | 148.5 | 147.1 | 148.3 | 148.2 | 146.7 | 1.08x |
| `query.eloquent-cache-explain` | — | — | 5.487 | 6.477 | 6.451 | 6.594 | 6.589 | 6.634 | 0.83x |
| `query.trace-recorder` | 1213.8 | 1289.6 | 1159.0 | 1182.8 | 1159.4 | 1172.2 | 1166.6 | 1174.6 | 1.03x |
| `report.page-report` | 538.2 | 540.6 | 754.8 | 759.6 | 752.4 | 833.0 | 827.5 | 830.0 | 0.65x * |
| `audit.code-auditor` | 23.9 | 23.6 | 40.0 | 49.5 | 49.1 | 48.9 | 49.1 | 49.2 | 0.49x * |
| `audit.php-code-rules` | — | — | 59.4 | 89.9 | 90.8 | 90.9 | 89.8 | 90.7 | 0.65x * |

"First" is the first release that has the case (`v0.10.0`, `v0.11.0` or `v0.13.0`). A value over 1.00x means that `v0.13.2` is faster. A dash (—) means that the release does not have the case. A star (*) marks a case that does more work in later releases (see the first report, and "What this run changes" below).

## Result: median of rounds (`us/op`, lower is better)

| Case | `v0.10.0` | `v0.10.1` | `v0.11.0` | `v0.11.1` | `v0.12.0` | `v0.13.0` | `v0.13.1` | `v0.13.2` | First → `v0.13.2` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `blade.leaf-static-slot` | 0.231 | 0.218 | 0.239 | 0.218 | 0.213 | 0.210 | 0.213 | 0.211 | 1.09x |
| `blade.self-closing-leaf` | 0.421 | 0.399 | 0.438 | 0.407 | 0.391 | 0.389 | 0.379 | 0.387 | 1.09x |
| `blade.card-class-merge` | 1.014 | 0.989 | 0.772 | 0.727 | 0.668 | 0.653 | 0.643 | 0.666 | 1.52x |
| `blade.button-multikey-merge` | 1.857 | 1.775 | 1.568 | 1.491 | 1.378 | 1.356 | 1.428 | 1.384 | 1.34x |
| `blade.memo-static` | 0.043 | 0.041 | 0.042 | 0.040 | 0.040 | 0.042 | 0.038 | 0.040 | 1.07x |
| `blade.memo-dynamic-scalar` | 0.109 | 0.106 | 0.114 | 0.104 | 0.101 | 0.096 | 0.099 | 0.096 | 1.14x |
| `blade.fold-dynamic-passthrough` | 0.859 | 0.625 | 0.374 | 0.340 | 0.312 | 0.310 | 0.315 | 0.317 | 2.71x |
| `blade.attribute-bag-merge` | 3.398 | 3.423 | 3.815 | 3.296 | 3.014 | 3.014 | 3.030 | 3.101 | 1.10x |
| `blade.parent-flat-echoes` | — | — | 0.678 | 0.582 | 0.545 | 0.538 | 0.563 | 0.571 | 1.19x |
| `blade.fragment-cache-hit` | — | — | 1.971 | 1.571 | 1.473 | 1.569 | 1.461 | 1.577 | 1.25x |
| `blade.bound-attrs-leaf` | — | — | — | — | — | 1.860 | 1.855 | 1.898 | 0.98x |
| `html.whitespace-compactor` | 360.9 | 403.0 | 394.8 | 344.1 | 317.7 | 325.9 | 325.0 | 385.4 | 0.94x |
| `html.svg-sprite-dedup` | 787.6 | 888.4 | 835.1 | 751.1 | 685.9 | 702.6 | 740.8 | 736.9 | 1.07x |
| `html.auditor` | 784.3 | 828.1 | 899.5 | 821.8 | 764.4 | 765.9 | 832.3 | 888.5 | 0.88x * |
| `html.cwv-early-hints-etag` | — | — | 30.1 | 26.1 | 25.1 | 26.3 | 27.3 | 33.5 | 0.90x |
| `query.digest-and-bottlenecks` | 177.1 | 190.7 | 177.6 | 155.7 | 150.8 | 154.7 | 162.5 | 157.1 | 1.13x |
| `query.eloquent-cache-explain` | — | — | 6.552 | 6.718 | 6.547 | 6.854 | 7.122 | 6.853 | 0.96x |
| `query.trace-recorder` | 1430.0 | 1495.8 | 1402.6 | 1252.2 | 1175.4 | 1262.8 | 1263.2 | 1211.8 | 1.18x |
| `report.page-report` | 634.6 | 630.0 | 949.2 | 829.7 | 758.7 | 908.2 | 926.5 | 875.7 | 0.72x * |
| `audit.code-auditor` | 27.8 | 27.8 | 51.1 | 54.4 | 50.5 | 54.4 | 55.5 | 51.8 | 0.54x * |
| `audit.php-code-rules` | — | — | 71.2 | 103.2 | 91.3 | 92.8 | 103.3 | 94.6 | 0.75x * |

Three of the 5 `v0.11.0` runs and two of the 5 `v0.11.1` runs were BUSY, so the medians of these two releases are too high. Use the best-round table for them.

## Comparison with the busy run

The change from the busy run (`docs/benchmarks/2026-12-06/`) to this run, for the first release that has the case and for `v0.13.2`. A negative value means that this run is faster.

| Case | Best round, first release | Best round, `v0.13.2` | Median, first release | Median, `v0.13.2` |
|---|---:|---:|---:|---:|
| `blade.leaf-static-slot` | +4% | -0% | -27% | -19% |
| `blade.self-closing-leaf` | +3% | +0% | -28% | -17% |
| `blade.card-class-merge` | -1% | -0% | -21% | -15% |
| `blade.button-multikey-merge` | +2% | +1% | -17% | -17% |
| `blade.memo-static` | -17% | +3% | -2% | -18% |
| `blade.memo-dynamic-scalar` | -4% | +0% | -9% | -21% |
| `blade.fold-dynamic-passthrough` | -1% | -1% | -15% | -20% |
| `blade.attribute-bag-merge` | +2% | +0% | -20% | -16% |
| `blade.parent-flat-echoes` | +2% | -1% | -8% | -14% |
| `blade.fragment-cache-hit` | +1% | -7% | +1% | -9% |
| `blade.bound-attrs-leaf` | -10% | +0% | -15% | -17% |
| `html.whitespace-compactor` | +3% | -0% | -18% | -0% |
| `html.svg-sprite-dedup` | +2% | +2% | -18% | -19% |
| `html.auditor` | +2% | +0% | -15% | -16% |
| `html.cwv-early-hints-etag` | -4% | -1% | -5% | -6% |
| `query.digest-and-bottlenecks` | +8% | -3% | -22% | -25% |
| `query.eloquent-cache-explain` | +0% | +0% | -7% | -27% |
| `query.trace-recorder` | +4% | -2% | -21% | -30% |
| `report.page-report` | +9% | -1% | -7% | -28% |
| `audit.code-auditor` | +12% | -2% | -6% | -30% |
| `audit.php-code-rules` | -0% | +1% | -14% | -29% |

- **The best round agrees.** For `v0.13.2`, all 21 cases are within 7% of the busy run (20 of them within 3%). For the first release, 16 of 21 cases are within 4%. The five others are `blade.memo-static` (-17%, a case of 35 to 42 ns), `blade.bound-attrs-leaf` (-10%), `query.digest-and-bottlenecks` (+8%), `report.page-report` (+9%) and `audit.code-auditor` (+12%).
- **The median fell.** The median of rounds is 15% to 30% lower in most cases. The median includes the load, so the busy run's medians were too high.

## What this run changes

### Confirmed

- **The three speedups are real.** Both runs show them in both tables:

  | Case | `v0.10.0` → `v0.13.2`, best round, busy run | This run |
  |---|---:|---:|
  | `blade.fold-dynamic-passthrough` | 0.767 → 0.306 us (2.51x) | 0.756 → 0.304 us (**2.49x**) |
  | `blade.card-class-merge` | 0.936 → 0.634 us (1.48x) | 0.929 → 0.633 us (**1.47x**) |
  | `blade.button-multikey-merge` | 1.624 → 1.332 us (1.22x) | 1.654 → 1.350 us (**1.23x**) |

  The steps are at the same releases: `v0.10.1` and `v0.11.0` for the fold case, `v0.11.0` for the two merge cases.
- **No change in the other Blade, HTML and query cases** (except `query.eloquent-cache-explain`, below). Best round, first release → `v0.13.2`: 0.90x to 1.08x.
- **The `v0.12.0` memo speedup does not show.** The memo cases take 34 to 114 ns. This machine cannot resolve a change of that size at this load.

### Corrected

- **`audit.php-code-rules` at `v0.11.1`:** the busy run showed 117.7 us. This run shows 89.9 us. The busy value was noise. The case steps from 59.4 us (`v0.11.0`) to about 90 us (`v0.11.1`) and stays there.
- **`audit.code-auditor`:** the step is in two parts: 23.9 → 40.0 us at `v0.11.0` (the 7 plain-PHP rules), and 40.0 → 49.5 us at `v0.11.1` (the more precise rules). After `v0.11.1` it does not change (48.9 to 49.2 us).
- **`report.page-report`:** the case has a second step at `v0.13.0`: 752.4 → 833.0 us (+11%). The busy run showed it too (753.0 → 916.7 us), but the noise hid its size. `v0.13.0` added the `livewire-lazy-candidate` characteristic to the page report: each page now gets one more check. The output hash is the same. The first step is at `v0.11.0` (538.2 → 754.8 us, the two new finding extractors).
- **`query.eloquent-cache-explain`:** the busy run left this case open. In the best round of both runs, the case steps at `v0.11.1` (5.487 → 6.477 us here, +18%) and stays near 6.5 us after it. `v0.11.1` added the table-scoped `EXPLAIN` index advisor on this path. The output hash is the same. Thus this is probably a real cost of the new advisor logic, about 1 us per operation. The median does not show the step, because 3 of the 5 `v0.11.0` runs were BUSY.

## To get exact numbers

A load under the core count is not enough on this machine: the noise at a load of 11 to 14 is still 1.36x (median) between rounds. For the next release benchmark:

- Use `perf:benchmark --wait-quiet --quiet-load=<a low value>` (in `dev` after `v0.13.2`) so that each case waits for a lower load, for example `--quiet-load=4`.
- Or run when `uptime` shows a 1-minute load under about 4.
