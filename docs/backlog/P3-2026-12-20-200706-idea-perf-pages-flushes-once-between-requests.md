# (idea) `perf:pages` Clears the `once()` Memo Before Each Measured Request

Created: 2026-12-20 20:07:06
Priority: **P3** (the query count of a page that memoizes with `once()` is too low with no word of warning, but the page itself is not slower)
GitHub Issue: [#117](https://github.com/olgunozoktas/laravel-page-performance/issues/117)
Tags: idea, back-end
Group: perf:pages
Need: read from the code on `dev` (v0.13.3) on 2026-12-20: `grep -rn 'Once' src` finds no `Once::flush()`; `PageMeasurer::onceWarmup()` and each `PageMeasurer::once()` run `Kernel::handle()` in one PHP process, and `--as` gives the same `Authenticatable` object to each request (`SessionGuardHelper::resolveActor()` runs one time). Laravel clears the memo only in the test lifecycle (`InteractsWithTestCaseLifecycle`: `Once::flush()`). In a Laravel application, a static method that wraps a query in `once()`, with a closure that captures the user, gave 1, 0 and 0 reads for 3 in-process requests with the same user object; a real request reads 1 time. `perf:pages --queries` showed the page with 1 query less than a real request.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

Laravel's `once()` keeps a value in static state for the life of the PHP process. Under PHP-FPM, PHP clears all static state after each request, so the memo starts empty. `perf:pages` sends the warm-up request and every measured request through the HTTP kernel in one process, and it never calls `Illuminate\Support\Once::flush()`. So the memo of the warm-up answers each measured request.

The memo key is the calling object (or the `Once` store itself for a static call) plus a hash of the call site and of the values that the closure captures. A captured object is compared by identity. With `--as`, the same user object goes to each request. An object that lives across the requests (for example a container singleton) also keeps the memo of its instance methods. A method such as this one is then read from the database only in the warm-up:

```php
final class TeamDirectory
{
    /** @return Collection<int, User> */
    public static function membersVisibleTo(User $user): Collection
    {
        return once(fn (): Collection => User::query()->whereBelongsTo($user->team)->get());
    }
}
```

The measured runs show 0 reads for it. The report then gives a query count and a time that are lower than a real request has. The report still finds a repeated query inside one request, but the base count is wrong. A reader who compares a page before and after a `once()` change sees a gain that is too large.

## Context and token budget

- Required context: `src/PageMeasurer.php` (`resetRunState()`, `onceWarmup()`, `once()`, `executeWithOneRedirect()`), `src/SessionGuardHelper.php`, `tests/Feature/PageMeasurerSessionGuardTest.php`.
- Excluded context: the Blade optimizer, `perf:audit`, the benchmark harness, the reporters (the output does not change).
- Estimated context pack: approximately 6k tokens (estimated: UTF-8 bytes / 4 over the two source files above, 17,441 bytes measured 2026-12-20, plus the test file).
- Estimated delivery budget: S, 1 loop cycle and 10k–20k total tokens.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] [back-end] **Clear the memo before each request.** In `PageMeasurer::resetRunState()` (it runs before the warm-up and before each measured run), call `Illuminate\Support\Once::flush()`. `Once` exists in Laravel 11 and later; `composer.json` needs `laravel/framework` `^12.0|^13.0`, so no version check is needed.
  - Tests: a test route that calls a static `once()` around a query, with a closure that captures the signed-in user; a `PageMeasurer` with `actingAs` and 3 measured runs gives 1 query in each measured run (the warm-up does not capture queries, so assert the fixed count).
  - Tests: a route without `once()` gives the same counts as before the change.
- [ ] [docs] **Tell users.** One README line under `perf:pages`: each measured request starts with an empty `once()` memo, as a PHP-FPM request does. One line under `## [Unreleased]` in `CHANGELOG.md`: the query count of a page that uses `once()` can go up by the reads that the warm-up hid.

## Acceptance

- `vendor/bin/pest --filter="once memo"` passes with the cases above (the new test names contain "once memo").
- `grep -n 'Once::flush' src/PageMeasurer.php` prints one line inside `resetRunState()`.
- The owner sees: a page that memoizes with `once()` shows the same query count in `perf:pages` as in a real request.

## Tradeoffs & risks

- A memo that the application fills at boot, outside a request, is cleared too. A real PHP-FPM request fills it again at boot, and `perf:pages` does not boot again between requests, so the first measured read moves into the request. This is closer to a real request, but say it in the CHANGELOG line.
- Out of scope: the reuse of one actor object between requests also keeps relations and attributes that a page loads on the user (for example `$user->loadMissing('roles')`). A fresh actor for each request is a separate idea, when a measurement shows it.

## How to work on this

Start with [`docs/backlog/P3-2026-12-20-200706-idea-perf-pages-flushes-once-between-requests.md`](P3-2026-12-20-200706-idea-perf-pages-flushes-once-between-requests.md), after the owner's `go`. Add the call in `PageMeasurer::resetRunState()`, then the test route and the tests in `tests/Feature/PageMeasurerSessionGuardTest.php` (or a new test file next to it), then the README and CHANGELOG lines. A change to this package gets its tests: write them, run `vendor/bin/pest --filter="once memo"`, and break the new line once (remove the call; the test must fail). Run `public-scan --repo laravel-page-performance --head-only` before the push, and open the PR to `dev`.
