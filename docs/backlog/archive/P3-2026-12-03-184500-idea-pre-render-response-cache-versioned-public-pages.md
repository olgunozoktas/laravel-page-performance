# Pre-Render Response Cache For Versioned Public Pages

Created: 2026-12-03 18:45:00
Priority: **P3** (size L with an estimated gain only; it needs a measured render cost and a split into tasks first)
GitHub Issue: [#72](https://github.com/olgunozoktas/laravel-page-performance/issues/72)
Archived: 2026-12-04 — not planned: on a real Livewire application, 0 of 19 public pages pass the refusal list, because each page carries a `wire:snapshot` (see Measurement).
Tags: idea, go, back-end, security
Approved: 2026-12-03
Group: HTTP helpers
Need: measured 2026-12-04 00:33+03:00 (PHP 8.4.28, opcache on): `perf:pages --repeat=5` as a guest on the 19 public pages of a real Livewire application. Medians were 42-314 ms, so the render time passes the 20 ms bar, but each page carries a `wire:snapshot` (337-363 bytes) and Livewire's `no-store`. The refusal list stores 0 of 19 pages.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `AddPerformanceHints:<seconds>` can mark a safe public response `public`, so a CDN can cache it. Without a CDN, Laravel still renders the page for each request.
- `AddWeakEtag` returns `304 Not Modified` only after the full render, because it hashes the rendered body.
- A route whose output depends only on the release, the content revision, the host and the locale can keep its rendered body in the Laravel cache and return it, or its `304`, without a render.
- A code review on 2026-12-03 estimated 20–100 ms per hit for routes in that render-time range. That number is an estimate, not a measurement.
- The cache is a security surface: a personal page in a shared cache leaks data. It must refuse every response that the public cache refuses (cookies, CSRF tokens, `wire:snapshot`, an `Authorization` header, a `login_*` session key, an explicit `private` / `no-store` policy) and also CSP nonces.
- The middleware is shared with `laravel-blade-optimizer`: change it in this repository, then run `bin/sync-blade-optimizer --apply`.

## Context and token budget

- Required context: `src/Http/Middleware/AddPerformanceHints.php`, `src/Http/Middleware/AddWeakEtag.php`, `tests/Feature/HintsSafetyProfilerListenersAndMemoTest.php`
- Excluded context: the Blade compiler (`src/Blade/`) and the sweep (`src/PageMeasurer.php`): the cache works on the response, not on the render.
- Estimated context pack: approximately 3.3k tokens for the two middleware files, UTF-8 bytes / 4 (13,056 bytes measured 2026-12-03), plus the test file.
- Estimated delivery budget: L, 80k–160k total tokens over 4–6 loop cycles. Split it into a `feature` file and task files before any build.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [x] **Measure first.** Run `php artisan perf:requests` on one public versioned route of a real application, and write the median render time into this file's `Need:` line.
- [ ] **Add an opt-in middleware** `Olgun\PagePerformance\Http\Middleware\CachePublicResponse` (its own file) with a route parameter for the TTL. Key: release id (config `page-performance.response_cache.release`), host, path, sorted query, locale, and the request headers that the route declares as variants.
- [ ] **Refuse every unsafe response** with the same checks as `AddPerformanceHints::applySafePublicCache()`, plus a CSP nonce in the body. Move the shared checks into one class that both middlewares call.
- [ ] **Return the cached body or its `304`.** Keep the status, the `Content-Type`, the `ETag` and the `Link` header. Never keep `Set-Cookie`.
- [ ] **Sync** the new middleware to `laravel-blade-optimizer` with `bin/sync-blade-optimizer --add=Http/Middleware/CachePublicResponse.php --apply`, or record why it stays in this package only.
- [ ] **Document** the middleware, its key and its refusals in `README.md`.

## Acceptance

- `vendor/bin/pest tests/Feature/PublicResponseCacheTest.php` passes. It proves: a second request returns the cached body with no render; a changed release id renders again; two hosts never share an entry; each refusal case (cookie, CSRF token, `wire:snapshot`, `Authorization`, `login_*` session, `private` / `no-store`, CSP nonce) is never stored.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: a public page that answers from the cache, with the render time from `perf:requests` before and after in the PR.

## Measurement (2026-12-04, the reason for the archive)

- Method: `SESSION_DRIVER=array CACHE_STORE=array php -d opcache.enable_cli=1 artisan perf:pages --repeat=5 --no-html-audit --timeout=20 --json`, as a guest, on a real Livewire application with 19 public marketing and documentation pages.
- Render time: medians from 42.2 ms to 314.5 ms (the machine was under load, so the times are high, but each page is above the 20 ms bar even at half the value).
- Cacheability: each of the 19 pages has the diagnosis `uncacheable` and a `wire:snapshot` of 337-363 bytes. `uncacheable` means a Livewire component is on the page and the response has `no-store` (`RequestMeasurement::isUncacheable()`).
- The item's own refusal list must refuse a `wire:snapshot`, because the snapshot carries a per-request checksum. A shared copy of that body is the leak that the public cache already prevents (`RequestMeasurement::carriesPerSessionState()`). So the cache would store 0 of 19 pages and save 0 ms.
- A page without any Livewire component, CSRF token or cookie is already safe for `AddPerformanceHints:<seconds>` and a CDN. That path needs no new middleware.
- Decision: archive. No code changed. Open the idea again only when an application has public pages with no per-request state and a measured render time above 20 ms.

## Tradeoffs & risks

- A wrong key leaks one visitor's page to another. The refusal list and the host key must be tested as hard as the public cache.
- Stale content after a deploy when the release id does not change. The release id must come from the deploy (for example a Git commit or a build number).
- Memory or Redis use grows with routes times variants: bound it with the cache TTL and a route allow-list.

## How to work on this

Start with the measurement in [`docs/backlog/P3-2026-12-03-184500-idea-pre-render-response-cache-versioned-public-pages.md`](P3-2026-12-03-184500-idea-pre-render-response-cache-versioned-public-pages.md). If the median render time is small, move this file to `docs/backlog/archive/` with the number. If it is worth it, split it with `/backlog-plan` into a feature file and task files (the shared refusal class first, then the middleware, then the sync and the README). Run only the new test file: `vendor/bin/pest tests/Feature/PublicResponseCacheTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files.
