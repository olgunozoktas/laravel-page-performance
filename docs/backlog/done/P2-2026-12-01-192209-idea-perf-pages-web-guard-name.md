# perf:pages signs in with the default guard, and fails after an API route

Created: 2026-12-01 (UTC)
Approved: 2026-12-02 (UTC)
Done: 2026-12-02 (UTC) — added `page-performance.guard` (`web` default), extracted `SessionGuardHelper` to resolve the session key from the configured session guard and reset `Auth::forgetGuards()` + default guard between pages, documented in README, and proved with Pest tests and an isolated mutation check.
Priority: **P2**
Tags: idea, back-end
Group: perf:pages
Need: with v0.6.0, a full `php artisan perf:pages --as=<user>` sweep failed on 102 pages with
"Method Illuminate\Auth\RequestGuard::getName does not exist" after it measured an API route. With `--only=<part>`
(no API route) the same pages measured correctly.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `PageMeasurer` puts the user id in the session with `Auth::getName()`. That reads the DEFAULT guard.
- An API route with `auth:sanctum` (or another token guard) makes the default guard a `RequestGuard` for the rest of
  the process. `RequestGuard` has no `getName()`, so each later page throws.
- The session key belongs to the session guard (`web` by default), not to whatever guard is the default now.

## Items

- [x] Use the session guard for the key: `Auth::guard(config('page-performance.guard', 'web'))->getName()`.
- [x] Reset the auth manager's resolved guards between pages (`Auth::forgetGuards()`), so one page's guard state does
      not reach the next page.
- [x] README: the guard option.

## Acceptance

- Tests in this package (`vendor/bin/pest`): a sweep that measures a token-guard API route first, then a signed-in web
  page, returns 200 for the web page. Break the fix; name the failing test.

## Tradeoffs

- An application whose session guard is not `web` must set the option.
