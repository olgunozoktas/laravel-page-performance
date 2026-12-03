# Add `--ignore-comments` and configurable volatile-pattern normalizers to `perf:blade-parity`

GitHub Issue: [#66](https://github.com/olgunozoktas/laravel-page-performance/issues/66)
Done: 2026-12-03 — branch `feat/parity-ignore-comments-and-patterns`: `--ignore-comments` (Livewire markers kept), `parity_ignore_patterns` with invalid entries skipped and named, hint when `minifyWhitespace(true)` is on; next release after v0.12.0
Created: 2026-12-03 (UTC)
Priority: **P3**
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: measured 2026-12-03 05:36+03:00 via `php artisan perf:blade-parity --ignore-whitespace` on a Laravel + Livewire application with `minifyWhitespace(true)` enabled — pages with 100% identical markup still reported `DIFF` because `minifyWhitespace(true)` intentionally strips non-conditional HTML comments (`<!-- section -->`) and widgets generate per-request random DOM IDs (`id="widget-Ab3x9Z"`).
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `CheckBladeParity::normalizeHtml()` normalizes CSRF tokens, `wire:snapshot`, `wire:id`, and CSP `nonce` attributes, and `--ignore-whitespace` collapses inter-tag whitespace.
- Applications that enable `PagePerformance::optimize()->minifyWhitespace(true)` intentionally strip non-conditional HTML comments (`<!-- ... -->`, keeping Livewire `<!--[if ...` markers), which creates expected diffs against stock Blade during `perf:blade-parity`.
- Similarly, components that emit per-request random element IDs (`Str::random()`) cause false diffs unless the application can configure regex normalizers in `config/page-performance.php` (`parity_ignore_patterns`).

## Items

- [x] Add `--ignore-comments` option to `CheckBladeParity` (automatically enabled or suggested when `BladeConfig::shouldMinifyWhitespace()` is true) that strips non-conditional `<!-- ... -->` HTML comments while preserving Livewire `<!--[if ...` markers.
- [x] Support optional `config('page-performance.parity_ignore_patterns', [])` (`pattern => replacement`) in `CheckBladeParity::normalizeHtml()` with safe regex validation.
- [x] Add feature tests verifying `--ignore-comments` preserves Livewire comment markers and custom `parity_ignore_patterns` normalize random IDs without masking real markup diffs.

## Acceptance

- `./vendor/bin/pest tests/Feature/CompileTierHtmlParityTest.php` passes with assertions for `--ignore-comments` and `parity_ignore_patterns`.
- The owner sees: `php artisan perf:blade-parity --ignore-whitespace --ignore-comments` reports clean `PASS` on applications using `minifyWhitespace(true)` and dynamic element IDs.
