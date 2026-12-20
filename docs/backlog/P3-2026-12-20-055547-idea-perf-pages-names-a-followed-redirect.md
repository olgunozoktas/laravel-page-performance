# (idea) `perf:pages` Names a Followed Redirect, and Asks for `--as`

Created: 2026-12-20 05:55:47
Priority: **P3** (the numbers of signed-in routes are wrong with no word of warning, but `--as` gives correct numbers)
GitHub Issue: [#115](https://github.com/olgunozoktas/laravel-page-performance/issues/115)
Tags: idea, back-end
Group: perf:pages
Need: read from the code on `dev` (v0.13.3) on 2026-12-20: `PageMeasurer::executeWithOneRedirect()` follows one GET redirect and returns the path in `$followed`; `RequestMeasurement` keeps it as `followedTo`; no reporter, table or JSON writer in `src/` reads `followedTo` (`grep -rn followedTo src`). In one application, `php artisan perf:pages` with no `--as` measured the login page 80 times, once for each signed-in route, and printed each result under the route's own name.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

With no `--as=<user>`, each route behind the `auth` middleware answers with a redirect to the login page. `perf:pages` follows it and measures the login page. The report then shows the login page's queries, bytes and defects under the name of each signed-in route. A reader sees 80 fast, small pages, and nothing says that none of them was measured.

The data is there already: `RequestMeasurement::$followedTo` holds the path that was measured. Only the output does not use it.

## Context and token budget

- Required context: `src/PageMeasurer.php` (the redirect, lines 278–291), `src/RequestMeasurement.php`, `src/Console/MeasurePages.php`, `src/Console/RendersPageReport.php`.
- Excluded context: the Blade optimizer, `perf:audit`, the benchmark harness.
- Estimated context pack: approximately 9k tokens (estimated: UTF-8 bytes / 4 over the files above, not measured).
- Estimated delivery budget: S, 1–2 loop cycles and 15k–30k total tokens.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] [back-end] **Name the followed path.** In the table, a page with `followedTo` shows it beside the route (for example `dashboard → /login`); in `--json`, each page has `followed_to` (null when no redirect was followed).
  - Tests: a route that redirects shows the target in the table and in the JSON; a route that does not redirect shows nothing new.
- [ ] [back-end] **One warning for many redirects to one path.** When 2 or more pages were followed to the same path, print one line after the table: `<n> pages redirected to <path> and were measured as <path>. Pass --as=<user id or email> to measure them signed in.` Write it to the JSON summary too.
  - Tests: three `auth` routes and no `--as` give the line with `3`; the same routes with `--as` give no line.
- [ ] [back-end] **Keep the baseline honest.** `--save-baseline` and `--compare` skip a page whose `followedTo` is set, or store it under the followed path, so that a CI baseline is not built from login-page numbers.
- [ ] [docs] **Tell users.** One README line under `perf:pages`: with no `--as`, a signed-in route is measured as its redirect target. A line under `## [Unreleased]` in `CHANGELOG.md`.

## Acceptance

- `vendor/bin/pest --filter="followed redirect"` passes with the cases above (the new test names contain "followed redirect").
- `php artisan perf:pages --json` on a test application with `auth` routes has `"followed_to": "/login"` for each of them, and the warning line.
- The owner sees: a run with no `--as` says at once that the signed-in pages were not measured.

## Tradeoffs & risks

- A redirect can be on purpose (an old address that moved). The line only states what happened; it does not fail the run.
- The JSON gains one key; a reader that rejects unknown keys must accept it. Say so in the CHANGELOG line.

## How to work on this

Start with [`docs/backlog/P3-2026-12-20-055547-idea-perf-pages-names-a-followed-redirect.md`](P3-2026-12-20-055547-idea-perf-pages-names-a-followed-redirect.md), after the owner's `go`. Begin in `RendersPageReport`, then the JSON writer, then the baseline. A change to this package gets its tests: write them, run `vendor/bin/pest --filter="followed redirect"`, and break the new line once. Run `public-scan --repo laravel-page-performance --head-only` before the push, and open the PR to `dev`.
