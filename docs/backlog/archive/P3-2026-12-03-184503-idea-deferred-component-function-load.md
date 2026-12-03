# Defer A Component's Function Load When Every Call Is Conditional

Created: 2026-12-03 18:45:03
Priority: **P3** (a micro gain per skipped component; the gain is an estimate)
GitHub Issue: [#74](https://github.com/olgunozoktas/laravel-page-performance/issues/74)
Archived: 2026-12-03 — not planned: the measured gain is under the noise limit of about 3% (see Measurement).
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: measured 2026-12-03 23:08+03:00 (PHP 8.4.28, opcache on, paired A/B): 81 ns saved per render (2.72%) on a 2963 ns view with 4 rendered components and 4 components in a false `@if`; under the noise limit of about 3%.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `src/Blade/BladeCallEmitter.php` hoists one `if (! function_exists(...)) { require_once $__perfRt->compileFunction(...); }` guard per component to the top of the compiled view.
- When every call of a component is inside a branch that does not run (for example `@if ($user->isAdmin())`), the view still probes, and on a cold worker loads, that component's function.
- A code review on 2026-12-03 estimated one function probe saved per skipped component per view. That number is an estimate, not a measurement.
- `BladeCallEmitter.php` is shared with `laravel-blade-optimizer`: change it here, then run `bin/sync-blade-optimizer --apply`.

## Context and token budget

- Required context: `src/Blade/BladeCallEmitter.php`, `src/Blade/BladeMemoEmitter.php`, `tests/Feature/RuntimeDirectPropsAndElisionTest.php`
- Excluded context: the HTTP middleware, the sweep and the audit code.
- Estimated context pack: approximately 5.8k tokens for the two emitter files, UTF-8 bytes / 4 (23,002 bytes measured 2026-12-03), plus the test file.
- Estimated delivery budget: M, 30k–80k total tokens over 2 loop cycles.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [x] **Measure first.** Add the benchmark case with conditional components to `src/Benchmark/Cases/`, run `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=9`, and write the number into this file's `Need:` line.
- [ ] **Find conditional-only calls** at compile time in `BladeCallEmitter.php`: a component whose every call is inside a control-flow block.
- [ ] **Emit the load guard at the call site** for those components, and also on a memo miss. Keep the hoisted guard for unconditional and repeated calls.
- [ ] **Sync** with `bin/sync-blade-optimizer --apply`.

## Acceptance

- `vendor/bin/pest tests/Feature/DeferredFunctionLoadTest.php` passes. It proves: a component used only in a false `@if` branch is never loaded; a component used outside a branch keeps the hoisted guard; the HTML is byte-equal with and without the change.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: the benchmark case's before and after times in the PR, with exact parity.

## Tradeoffs & risks

- A call site guard inside a loop adds one probe per iteration: keep the hoisted guard when a conditional call sits in a loop.
- More compiler branches make the emitted code harder to read. Drop the idea if the benchmark shows no gain over noise.

## How to work on this

Start with the benchmark case in [`docs/backlog/P3-2026-12-03-184503-idea-deferred-component-function-load.md`](P3-2026-12-03-184503-idea-deferred-component-function-load.md). If the gain is under noise, archive this file with the number. Else build it in `BladeCallEmitter.php`, then sync. Run only the new test file: `vendor/bin/pest tests/Feature/DeferredFunctionLoadTest.php`; then `vendor/bin/pint --test`, `vendor/bin/phpstan analyse` on the changed files, and `bin/sync-blade-optimizer --check`.

## Measurement (2026-12-03, the reason for the archive)

- Method: one view with 4 unconditional components and 4 components inside `@if ($isAdmin)` with `$isAdmin = false`. View A is the compiled view of today (8 hoisted `function_exists` guards). View B is the same compiled view without the 4 guards of the skipped components (the result that a deferred guard gives, because the false branch never reaches a call-site guard). HTML parity of A and B: exact.
- Run: PHP 8.4.28, `opcache.enable_cli=1`, `opcache.file_update_protection=0` (else OPcache does not cache a new file in its first 2 seconds and the larger view A compiles again on each include, which gave a false 6–10% gain). 2,000 warm-up pairs, then 81 rounds of 500 renders each, A and B in alternating order. The machine load was about 19 on 14 cores.
- Result: median render A 2963 ns, B 2882 ns; median paired gain 81 ns (2.72%), interquartile range 26–129 ns. One `function_exists` probe costs 16–30 ns, so the gain is the 4 probes and nothing more.
- On a real page (milliseconds per request) the gain is far below 0.1%. With the warmed bundle (`blade:warm`) every component function is defined at worker boot, so a deferred guard saves only the probe. Without the bundle, on PHP-FPM, a skipped component costs one `compileFunction()` check (about 1.7 µs measured) and one `require_once` per request; the bundle already removes that cost for every component, used or not.
- Decision: archive, as the item's own rule says ("Drop the idea if the benchmark shows no gain over noise"). No code changed.
