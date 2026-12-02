# Emit `EncodedHtmlEscaper::escape()` in `FoldPlaceholderEngine` instead of Laravel `e()`

GitHub Issue: [#53](https://github.com/olgunozoktas/laravel-page-performance/issues/53)
Created: 2026-12-02 (UTC)
Priority: **P2**
Tags: idea, back-end
Group: Blade optimizer
Need: measured 2026-12-03 01:08+03:00 via `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=3 --scale=0.5` — `blade.fold-dynamic-passthrough` ran at `0.92 us/op` (`2.307 ms` CPU for 2,500 ops), versus `0.25 us/op` for `blade.leaf-static-slot` and `0.42 us/op` for `blade.self-closing-leaf`, because `FoldPlaceholderEngine.php` lines 187 and 254 still emit `e(...)` and `{{ expr }}` (which Laravel 13 compiles to `e()`, allocating `EncodedHtmlString` + closures per dynamic prop/attribute) instead of `EncodedHtmlEscaper::escape(...)`.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- Compiled Blade components (`compile: true`) rewrite standard Blade `{{ ... }}` echos to `EncodedHtmlEscaper::escape(...)` via `BladeWrapper`, avoiding Laravel 13's per-echo `e()` overhead (`DeferringDisplayableValue` / `Htmlable` dispatch and `EncodedHtmlString` closure allocation) on scalar props.
- Dynamic compile-time folding (`FoldPlaceholderEngine::processAttributeMarkers()` at line 187 and `FoldPlaceholderEngine::restoreHtmlPlaceholders()` at line 254) currently restores bound props and attributes as `e($__perfAttr === true ? ... : $__perfAttr)` and `{{ $expr }}`.
- On Laravel 13 templates with many dynamic folded components (e.g. `autoSafeFold` on multi-prop cards), that causes folded templates to run slower than `compile: true` despite eliminating the wrapper call overhead.

## Items

- [ ] Replace `e(...)` in `FoldPlaceholderEngine::processAttributeMarkers()` (line 187) and `{{ expr }}` in `FoldPlaceholderEngine::restoreHtmlPlaceholders()` (line 254) with `<?php echo \Olgun\PagePerformance\Blade\EncodedHtmlEscaper::escape(...); ?>` while keeping exact `Htmlable` / `DeferringDisplayableValue` / double-encoding parity.
- [ ] Mirror the same change in the standalone optimizer package if applicable.
- [ ] Add a parity + compiled-output test verifying folded dynamic props emit `EncodedHtmlEscaper::escape(...)` and match stock Blade byte-for-byte for strings, `HtmlString`, integers, booleans, and XSS payloads, and mutation-prove the guard.

## Acceptance

- `./vendor/bin/pest tests/Feature/EscaperSlotBaglessAndDynMemoTest.php` passes with assertions covering dynamic folded props and bound attributes.
- `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --only=blade.fold-dynamic-passthrough --runs=7` reports lower `us/op` with `parity: exact`.
- The owner sees: dynamically folded Blade components (`fold: true` / `autoSafeFold`) match or beat `compile: true` throughput on Laravel 13 without sacrificing escaping parity.
