# Extract `View::share()` data in compiled `BladeWrapper` fallback for stock Blade parity

GitHub Issue: [#43](https://github.com/olgunozoktas/laravel-page-performance/issues/43)
Done: 2026-12-02 (UTC) — extracted `$__env->getShared()` in `BladeWrapper`'s `extract()` fallback branch (with stock Laravel precedence `caller > View::share() > @props default`, preserving `$app`/`$errors` guards and zero overhead on `DirectPropsCompiler`), mirrored to `laravel-blade-optimizer`, and verified with `ViewShareMultiMergeAndStringSlotTest` and an isolated `proof-copy` mutation check.
Created: 2026-12-02 (UTC)
Priority: **P2**
Tags: idea, go, back-end
Approved: 2026-12-02 (UTC) — "do all remaining optimizations too"
Group: Blade optimizer
Need: measured 2026-12-02 20:40+03:00 via `perf:blade-parity /iso-multi-blog --json` during `BladeParityIsolationTest` development — an anonymous Blade layout component (`<x-iso::shell>`) reading a `View::share('sharedSection', 'blog')` variable returned `equal: false` (offset 236, line 5: stock Blade rendered `data-section="blog"`, while compiled `BladeWrapper` rendered `data-section="none"`).
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- Stock Laravel Blade renders every anonymous component through `Illuminate\View\View::gatherData()`, which merges `$this->factory->getShared()` (`View::share(...)`) under `$this->data` so shared view variables are in scope inside component templates (with component props and slots winning over shared keys).
- In `BladeWrapper::wrap()` (`extract()` fallback branch, when `DirectPropsCompiler::canUse()` already rejected the component because it reads an undeclared free variable like `$sharedSection`), only `$__slots` and `$__data` are extracted — `$__env->getShared()` is not extracted.
- Keeping `DirectPropsCompiler` fast-path untouched (zero runtime cost for components that only read declared `@props`/`@aware`) and extracting `$__env->getShared()` with `EXTR_SKIP` only in the `extract()` fallback branch (after `$__slots` and `$__data`, excluding `__env`) closes this parity gap in both `laravel-page-performance` and `laravel-blade-optimizer`.

## Items

- [x] In `BladeWrapper::wrap()` (`extract()` fallback branch only), extract `$__env->getShared()` with `EXTR_SKIP` after `$__slots` and `$__data` (ensuring `$__env` is resolved when the fallback branch runs, and preserving component props, slots, and `$app`/`$errors` shadowing rules).
- [x] Mirror the same change in `olgunozoktas/laravel-blade-optimizer`.
- [x] Add parity tests covering `View::share()` read inside an anonymous component (both when shadowed by a `@props` variable and when read directly), and mutation-prove the guard.

## Acceptance

- `vendor/bin/pest tests/Feature/CompileTierHtmlParityTest.php` passes with an anonymous component reading a `View::share('sharedSection', 'blog')` variable matching stock Blade byte-for-byte, while a prop named `$sharedSection` still shadows the shared value.
- Break the `$__env->getShared()` extraction in `proof-copy run`; name the test that fails.
- The owner sees: pages whose layout or anonymous components read `View::share()` variables pass `php artisan perf:blade-parity` without refactoring them to explicit props.
