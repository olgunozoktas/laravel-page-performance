# `perf:blade-parity` reports DIFF on every page: the standard-Blade side drops the page's JSON-LD blocks

GitHub Issue: [#35](https://github.com/olgunozoktas/laravel-page-performance/issues/35)
Done: 2026-12-02 (UTC) — added `ParityRequestResetter` to `CheckBladeParity` (runs `Kernel::terminate()`, trims per-request terminating callbacks, forgets `scoped()` instances and matching Facade caches, flushes `ViewFactory::flushState()` and request-added `View::share()` keys, resets `Session`, `CookieJar`, `Vite`, `Context`, and `Livewire::flushState()`, evicts newly-resolved non-infrastructure container singletons, and honors optional `config('page-performance.parity_reset')`), documented reset scope in README, and proved with `BladeParityIsolationTest` and 4 isolated `proof-copy` mutation checks.
Created: 2026-12-02 (UTC)
Priority: **P2**
Tags: bug, back-end, blade-optimizer
Group: Blade optimizer
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- Found 2026-12-02 in a Laravel 13 + Livewire 4 host application with v0.7.0.
- `php artisan perf:blade-parity <url> --ignore-whitespace` gives DIFF on every page, also with one URL in each run.
- The page body adds its own JSON-LD blocks (Blog, ItemList, BreadcrumbList). The layout shell prints them with its
  own `@head` directive, after the body added them.
- The HTML that `perf:blade-parity` gets for the standard-Blade side has none of these blocks.
- The page that the web server serves has all of them: with the compile tier on, and also with the shell on standard
  Blade. So the command's standard-Blade baseline is wrong, not the optimizer.
- With several URLs in one run, the first diff offset grows from URL to URL (5189 -> 74415). So state carries from
  one request to the next inside the command.
- `CheckBladeParity::renderUrl()` calls `Kernel::handle()` on the same application for each render. It never calls
  `Kernel::terminate()`, and it does not reset scoped instances, the view factory's sections and stacks, or a
  singleton that the application uses to collect head blocks. That is the first place to look.

## Items

- [x] Find which state makes the standard-Blade render lose the JSON-LD blocks (a singleton collector, scoped
      instances, view factory sections or stacks, or the order of `disable()` and `flushState()`).
- [x] Make each render start from clean request state: call `Kernel::terminate()` after each request, reset scoped
      instances (`app()->forgetScopedInstances()`), and flush the view factory state (`flushState()`), or render each
      side in a fresh application instance.
- [x] Several URLs in one run give the same result for each URL as one URL in each run.
- [x] README: say which application state the command resets between renders, and what an application must reset
      itself (for example its own singletons), if anything.

## Acceptance

- Tests in this package (`vendor/bin/pest`): a fixture page whose body pushes a block that the layout prints in the
  head (through a singleton collector) gives PASS in `perf:blade-parity`; without the fix, the test fails.
- A test with 2 URLs in one run: each URL gives the same result as in a run of its own.
- Break the reset; name the test that fails.
- The owner sees: in the host application, `php artisan perf:blade-parity <url> --ignore-whitespace` gives PASS on a
  page with JSON-LD blocks.

## Tradeoffs

- A fresh application for each render is the safest isolation, but it is slower, and a route cache or a booted
  provider can behave differently from the served page.
