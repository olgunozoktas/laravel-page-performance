# Specialize Closed Leaf Component Calls With Known Prop And Attribute Keys

Created: 2026-12-03 18:45:04
Priority: **P3** (a micro gain per eligible call; the gain is an estimate and the parity risk is high)
GitHub Issue: [#75](https://github.com/olgunozoktas/laravel-page-performance/issues/75)
Done: 2026-12-03 — branch `feat/call-site-bound-sanitization`: call-site sanitization of bound non-prop attributes (`src/Blade/CallSiteSanitization.php`), benchmark case `blade.bound-attrs-leaf`; next release after v0.12.0
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: measured 2026-12-03 with paired alternating A/B runs (PHP 8.4.28, opcache on, `opcache.file_update_protection=0`): the full specialization saves 214 ns per call (1963 -> 1744 ns, 10.88%), parity exact. Call-site sanitization alone saves 72 ns (3.69%) on a badge leaf and 57 ns (6.46%) on an icon leaf. The direct prop-value call on top of it saves only 68 ns (3.74%, IQR 1.5-5.3%). Suite after the change (`php -d opcache.enable_cli=1 bin/benchmark --suite=blade`, 3 rounds x 15 runs, median): `blade.bound-attrs-leaf` 1.952 -> 1.856 us (-4.9%), `blade.card-class-merge` 0.682 -> 0.637 us (-6.6%), other cases within noise.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- A "closed leaf call" is a component call with no slot, no forwarded `$attributes` and no spread: the compiler knows every prop and attribute key at compile time.
- Today such a call still builds a dynamic attribute array, and each prop does up to two empty-source probes, in `src/Blade/BladeCallEmitter.php` and `src/Blade/DirectPropsCompiler.php`.
- The compiler can pass the prop values directly and emit sanitization only for the bound keys that stay in the attribute bag.
- A code review on 2026-12-03 estimated one dynamic attribute array and up to two probes per prop saved per eligible call. That number is an estimate, not a measurement.
- These files are shared with `laravel-blade-optimizer`: change them here, then run `bin/sync-blade-optimizer --apply`.

## Context and token budget

- Required context: `src/Blade/BladeCallEmitter.php`, `src/Blade/DirectPropsCompiler.php`, `src/Blade/BladeAttributeRenderer.php`, `tests/Feature/CompileTierHtmlParityTest.php`
- Excluded context: the HTTP middleware, the sweep, the audit code and the fold engine (`src/Blade/BladeFolder.php`).
- Estimated context pack: approximately 10.2k tokens for the three source files, UTF-8 bytes / 4 (40,939 bytes measured 2026-12-03), plus the test file.
- Estimated delivery budget: M, 30k–80k total tokens over 2–3 loop cycles.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [x] **Measure first.** Add the benchmark case to `src/Benchmark/Cases/` (added as `blade.bound-attrs-leaf` in `src/Benchmark/BenchmarkRegistry.php`), run `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=9`, and write the number into this file's `Need:` line.
- [x] **Detect closed leaf calls** in `BladeCallEmitter.php`: no slot, no `$attributes` forward, no spread, every key known. Built as call-site eligibility in `src/Blade/CallSiteSanitization.php`: the component has `@props` and uses `$attributes`; the call has no `{{ $attributes }}` spread, no `attributes` key and no repeated key; the component needs no `@aware` stack.
- Dropped, gain under noise: **Emit a direct call** that passes the prop values in order and keeps the expression order, `null` handling and prop aliases (kebab-case and camelCase). Not built: on top of call-site sanitization it saves 68 ns per call (3.74%, IQR 1.5-5.3%), at the noise limit. It needs rules for the evaluation order, a second prologue path and changes to the observed, memo and `usesThis` paths. Open it again as a new item if a measurement shows more gain.
- [x] **Emit sanitization** only for the bound keys that stay in the attribute bag; keep the general path for every other call.
- [x] **Sync** with `bin/sync-blade-optimizer --apply`.

## Acceptance

- `vendor/bin/pest tests/Feature/CallSiteSanitizationTest.php` passes (the test file has this name, because the built part is call-site sanitization). It proves: an eligible call sanitizes its bound non-prop keys at the call site and passes no bound-key list; a call with a forward, a repeated key, a `{{ $attributes }}` spread, an `@aware` stack, or a component without `@props` or without `$attributes` keeps the general path; the HTML is byte-equal to stock Blade.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: the benchmark case's before and after times in the PR, with exact parity.

## Tradeoffs & risks

- Parity risk: attribute order, `class` merge and escaping must stay byte-equal. The parity tests are the gate.
- More compiler paths to keep in step. Drop the idea if the benchmark shows no gain over noise.

## How to work on this

Start with the benchmark case in [`docs/backlog/P3-2026-12-03-184504-idea-closed-leaf-call-specialization.md`](P3-2026-12-03-184504-idea-closed-leaf-call-specialization.md). If the gain is under noise, archive this file with the number. Else build detection first, then emission, then sync. Run only the new test file: `vendor/bin/pest tests/Feature/ClosedLeafCallTest.php`; then `vendor/bin/pint --test`, `vendor/bin/phpstan analyse` on the changed files, and `bin/sync-blade-optimizer --check`.
