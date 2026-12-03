# Keep A Bare `Cache-Control: no-cache` That The App Set (Public Cache Residual)

Created: 2026-12-03 18:45:05
Priority: **P3** (an accepted residual from a review: the other guards cover personal pages, and apps can opt out with `no-store` or `private`)
GitHub Issue: [#76](https://github.com/olgunozoktas/laravel-page-performance/issues/76)
Tags: idea, back-end, security, needs-owner
Group: HTTP helpers
Need: measured 2026-12-03 21:37 +03:00 with `php -r` on Symfony HttpFoundation in this repository: a response with no policy and a response with `Cache-Control: no-cache` both give `get('Cache-Control') === 'no-cache, private'`, and `hasCacheControlDirective('no-cache')` and `hasCacheControlDirective('private')` are both true for each. The two cases cannot be told apart through the public API.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- Since PR [#70](https://github.com/olgunozoktas/laravel-page-performance/pull/70), `AddPerformanceHints::applySafePublicCache()` keeps an explicit `private`, `no-store` or `no-cache` policy that the app set. It tells "no policy" from "app policy" by the computed header string: Symfony's defaults (`no-cache, private`, `private, must-revalidate`) mean "no policy".
- A bare `no-cache` computes to the same string as the default. So a route with `AddPerformanceHints:<seconds>` and only `Cache-Control: no-cache` still gets `public, max-age=<seconds>`.
- `ResponseHeaderBag::hasCacheControlDirective()` reads the computed header, not the raw one. The raw directives are in the protected `$cacheControl` property only.
- An automated security review flagged this on 2026-12-03 as a fail-open. Its suggested fix (drop the default-string check) is wrong: it would refuse the public cache on every response.
- The other guards still apply: cookies, CSRF tokens, `wire:snapshot`, an `Authorization` header and a `login_*` session key always block the public cache. The README documents the limit.
- The middleware is shared with `laravel-blade-optimizer`: change it here, then run `bin/sync-blade-optimizer --apply`.

## Context and token budget

- Required context: `src/Http/Middleware/AddPerformanceHints.php`, `tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php`, `vendor/symfony/http-foundation/ResponseHeaderBag.php` (read only `computeCacheControlValue()` and `hasCacheControlDirective()`)
- Excluded context: the Blade compiler and the sweep.
- Estimated context pack: approximately 2.6k tokens for the middleware, UTF-8 bytes / 4 (10,375 bytes measured 2026-12-03), plus the test file.
- Estimated delivery budget: S, 10k–30k total tokens in 1 loop cycle.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] **Choose one way** to see the app's own policy (the open question below).
- [ ] **Implement it** in `AddPerformanceHints::hasAppCachePolicy()`.
- [ ] **Add the case** `'no-cache'` to the policy dataset in `tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php` (and the same case in `laravel-blade-optimizer`'s `tests/Feature/HintsSafetyAndMemoTest.php`).
- [ ] **Remove the limit** from `README.md` (both packages) and from `laravel-blade-optimizer`'s agent skill, then sync.

## Acceptance

- `vendor/bin/pest tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php` passes with the `'no-cache'` case: the header keeps `no-cache` and has no `public`.
- The case "applies the public cache to an anonymous page that set no policy of its own" still passes.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: a route with `Cache-Control: no-cache` keeps it under `AddPerformanceHints:60`.

## Tradeoffs & risks

- Reading Symfony's protected `$cacheControl` (a bound closure) couples the package to a Symfony internal; a future Symfony release can rename it. A fallback to today's string check is needed.
- A route or config opt-out avoids the coupling but asks the app to do one more step.

## Open questions

- Which way does the owner want: (a) read Symfony's raw `$cacheControl` with a bound closure and fall back to today's check; (b) a route default or request attribute such as `perf.no_public_cache` that the app sets; or (c) keep the documented limit and archive this item?

## How to work on this

Wait for the owner's `go` and the answer to the open question in `docs/backlog/P3-2026-12-03-184505-idea-public-cache-bare-no-cache-policy.md`. Then change `hasAppCachePolicy()`, add the test case, run only `vendor/bin/pest tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php`, break the new guard in a `proof-copy run` copy, run `bin/sync-blade-optimizer --apply`, and repeat the test in `laravel-blade-optimizer`.
