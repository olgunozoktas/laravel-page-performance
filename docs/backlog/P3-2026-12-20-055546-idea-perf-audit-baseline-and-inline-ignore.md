# (idea) A Baseline and an Inline Ignore for `perf:audit`

Created: 2026-12-20 05:55:46
Priority: **P3** (a reviewed false alarm comes back on each run and makes the run exit 1; no finding is wrong)
GitHub Issue: [#114](https://github.com/olgunozoktas/laravel-page-performance/issues/114)
Tags: idea, back-end
Group: Static auditor
Need: read from the code on `dev` (v0.13.3) on 2026-12-20: the `perf:audit` signature (`src/Console/AuditPerformance.php`, lines 20–25) has `--category`, `--changed`, `--engine` and `--json`, and no baseline or ignore option; `handle()` returns `FAILURE` for each finding with the severity `error` (line 116). In one application, `perf:audit --json` reported 298 findings, 100 of them errors. A review had read the errors and written the accepted false alarms in a register by hand; each later run reports them again and exits 1, so a new error does not show among them.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

`perf:pages` has a baseline (`--save-baseline=<file>` and `--compare=<file>`, `src/BaselineComparator.php`). `perf:audit` has none. So a team that reviewed its findings has two choices today: keep a register beside the tool and compare by eye, or stop using the exit code in CI.

Examples of findings that a review can accept:

- `lw-foreach-no-key` on a loop that renders a fixed list of links and never changes after the first render;
- `lw-poll-no-interval` on a Blade comment that only names `wire:poll`;
- `php-query-in-loop` on a loop that already runs one batch query for each chunk of 1,000 rows.

## Context and token budget

- Required context: `src/Console/AuditPerformance.php`, the finding class that it prints (follow `$finding->severity`), `src/BaselineComparator.php` (the shape of the perf:pages baseline), `tests/Feature/PerfAuditTest.php`.
- Excluded context: the Rust engine (`rust/perf-audit/`) unless the PHP engine and the Rust engine give findings in different shapes; the Blade optimizer.
- Estimated context pack: approximately 10k tokens (estimated: UTF-8 bytes / 4 over the files above, not measured).
- Estimated delivery budget: M, 2–3 loop cycles and 30k–60k total tokens.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] [back-end] **Save and read a baseline.** Add `--save-baseline=<file>` and `--baseline=<file>` to `perf:audit`. An entry holds the rule, the file (relative to the base path), a fingerprint of the finding's source line (trimmed, so that a line that moves still matches), and an optional `reason`. With `--baseline`, a finding that matches an entry is not printed and does not change the exit code; the summary line says how many were baselined. An entry that matches no finding is listed as stale (a warning, exit code unchanged).
  - Tests in `tests/Feature/PerfAuditTest.php`: save, then audit with the baseline gives exit 0; a new error gives exit 1 and only that error is printed; a line moved down still matches; a stale entry is named.
- [ ] [back-end] **Accept one finding in the code.** Read `// perf-audit:ignore[<rule>] <reason>` (PHP) and `{{-- perf-audit:ignore[<rule>] <reason> --}}` (Blade) on the line of the finding or on the line above. Both engines must honour it; when only the PHP engine can, filter after the Rust engine returns.
  - Tests: a comment with the rule hides that finding only; a comment with another rule hides nothing.
- [ ] [docs] **Tell users.** A README section "Accept a finding" with both ways, and a line under `## [Unreleased]` in `CHANGELOG.md`.

## Acceptance

- `vendor/bin/pest tests/Feature/PerfAuditTest.php --filter="baseline|ignore"` passes with the cases above.
- `php artisan perf:audit --save-baseline=perf-audit-baseline.json` then `php artisan perf:audit --baseline=perf-audit-baseline.json` exits 0 on the same code, and exits 1 after a new error is added.
- The owner sees: a reviewed application's `perf:audit` prints only new findings, and CI can use its exit code again.

## Tradeoffs & risks

- A baseline can hide a real problem forever. The `reason` field and the stale list keep it honest; `--baseline` never hides a finding of a file that is not in the baseline.
- The fingerprint must not depend on the line number, or every edit above a finding breaks the baseline.

## How to work on this

Start with [`docs/backlog/P3-2026-12-20-055546-idea-perf-audit-baseline-and-inline-ignore.md`](P3-2026-12-20-055546-idea-perf-audit-baseline-and-inline-ignore.md), after the owner's `go`. Plan first (`/backlog-plan`): read how `BaselineComparator` stores its file, and use the same JSON style. A change to this package gets its tests: write them, run `vendor/bin/pest tests/Feature/PerfAuditTest.php`, and break the new filter once. Run `public-scan --repo laravel-page-performance --head-only` before the push, and open the PR to `dev`.
