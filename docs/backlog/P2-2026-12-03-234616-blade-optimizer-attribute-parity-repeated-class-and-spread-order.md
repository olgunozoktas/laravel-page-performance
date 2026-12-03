# The compile tier gives other component HTML than stock Blade for a repeated `class` key and for a `{{ $attributes }}` spread

Created: 2026-12-03 23:46:16
Priority: **P2** (the optimizer prints other HTML than stock Blade on a live page; no error shows it)
GitHub Issue: [#86](https://github.com/olgunozoktas/laravel-page-performance/issues/86)
Tags: bug, back-end
Group: Blade optimizer
Need: measured 2026-12-03 23:45 with a Testbench script that renders each template once with stock Blade and once with `PagePerformance::optimize()->in($dir, compile: true, memo: false, fold: false)` (the same two-mode render as `tests/Feature/CallSiteSanitizationTest.php`), on `dev` code plus the call-site sanitization branch: 2 shapes give other HTML (the table under Context). A third shape (a second escape of a spread value) was seen in an earlier run, and did not show again in 7 tried shapes.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

The compile tier must print byte-equal HTML to stock Blade. These component calls do not (anonymous components under one path, `memo` and `fold` off):

| Shape | Component | Stock Blade | Optimizer |
|---|---|---|---|
| Repeated `class`: `<x-rp::badge class="base" :class="$cls" label="L" />`, `$cls = 'x'` | `@props(['label' => ''])` and `<span {{ $attributes->merge(['class' => 'badge']) }}>{{ $label }}</span>` | `<span class="badge x">L</span>` | `<span class="badge base x">L</span>` |
| Spread before a literal: `<x-rp::inner {{ $attributes }} id="a" />`, bag `['title' => 't']` | `<i {{ $attributes }}>i</i>` | `<i id="a" title="t">i</i>` | `<i title="t" id="a">i</i>` |
| Spread and a bound key with the same name: `<x-rp::pinner {{ $attributes }} :title="$t" />`, bag `['title' => '<b>bag</b>&']`, `$t = '<b>t</b>'` | `@props(['label' => ''])` and `<i {{ $attributes }}>{{ $label }}</i>` | `<i title="<b>bag</b>&"></i>` (the spread value wins) | `<i title="&lt;b&gt;t&lt;/b&gt;"></i>` (the explicit value wins) |

- **Repeated `class` or `style`:** `src/Blade/AttributePhpEmitter.php::compile()` joins a second `class` or `style` key to the first ("Combine duplicate `class` or `style` attributes on the same tag"). Stock Blade builds a PHP array for a component tag, so the last key wins. Check first whether the join is correct for another caller of `compile()` (for example a plain HTML tag), and keep it only there.
- **Spread order:** stock Blade puts the attributes of a `{{ $attributes }}` spread after the explicit attributes of the tag. The optimizer keeps the source order. When the spread and the tag have the same key, the order also decides which value wins (the third row).
- **Second escape of a spread value (not reproduced yet):** an earlier run showed the optimizer escaping a value from a spread bag again (stock `title="<b>bag</b>&"`, optimizer `title="&lt;b&gt;bag&lt;/b&gt;&amp;"`). These shapes print the same HTML in both modes: a spread alone, a spread with a literal or a bound key, a spread into a component with `@props`, a bound key into a component that spreads its own bag. Find the shape first.
- These files are shared with `laravel-blade-optimizer`: change them here, then run `bin/sync-blade-optimizer --apply`.

## Context and token budget

- Required context: `src/Blade/AttributePhpEmitter.php`, `src/Blade/BladeCallEmitter.php`, `src/Blade/CallSiteSanitization.php`, `tests/Feature/CallSiteSanitizationTest.php` (its two-mode render helper).
- Excluded context: the HTTP middleware, the sweep, the audit code and the fold engine (`src/Blade/BladeFolder.php`).
- Estimated delivery budget: M, 30k-80k total tokens over 2-3 loop cycles.
- Measured usage: Unknown until execution.

## Items

- [ ] **Repeated `class` / `style` on a component tag:** the last key wins, as in stock Blade. Keep the join only for a caller where stock Blade also joins (check each caller of `AttributePhpEmitter::compile()`).
- [ ] **Spread order:** put the attributes of a `{{ $attributes }}` spread after the explicit attributes, as stock Blade does, so that a key in both gets the spread value.
- [ ] **Second escape of a spread value:** find a shape that reproduces it. If one does, fix it; if none does after the two fixes above, write the shapes tried here and close this step.
- [ ] **Sync** with `bin/sync-blade-optimizer --apply`, then `bin/sync-blade-optimizer --check` exits 0, and add the same tests in `laravel-blade-optimizer`.

## Acceptance

- `vendor/bin/pest tests/Feature/ComponentAttributeParityTest.php` passes. It proves byte-equal HTML in both modes for each row of the table under Context, plus `class="a" class="b"` and `style` in the same shapes.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: `php artisan perf:blade-parity` gives no new DIFF on a page that uses these shapes.

## Tradeoffs & risks

- A change of the spread order touches every call with a spread: the existing parity tests (`tests/Feature/CompileTierHtmlParityTest.php`) are the gate.
- An application may rely on the joined `class` today: say the change in the README and in the release notes.

## How to work on this

Start with the repeated `class` row: it has one place (`AttributePhpEmitter::compile()`). Then the spread order. Run only the new test file: `vendor/bin/pest tests/Feature/ComponentAttributeParityTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files, and `bin/sync-blade-optimizer --check`.
