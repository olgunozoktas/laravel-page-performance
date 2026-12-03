# Specialize Closed Leaf Component Calls With Known Prop And Attribute Keys

Created: 2026-12-03 18:45:04
Priority: **P3** (a micro gain per eligible call; the gain is an estimate and the parity risk is high)
GitHub Issue: [#75](https://github.com/olgunozoktas/laravel-page-performance/issues/75)
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: not measured: add a `bin/benchmark --suite=blade` case with a leaf component called with only literal and bound keys, and compare the time with the general path; the idea is worth it when the gain is more than noise (about 3%).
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

- [ ] **Measure first.** Add the benchmark case to `src/Benchmark/Cases/`, run `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=9`, and write the number into this file's `Need:` line.
- [ ] **Detect closed leaf calls** in `BladeCallEmitter.php`: no slot, no `$attributes` forward, no spread, every key known.
- [ ] **Emit a direct call** that passes the prop values in order and keeps the expression order, `null` handling and prop aliases (kebab-case and camelCase).
- [ ] **Emit sanitization** only for the bound keys that stay in the attribute bag; keep the general path for every other call.
- [ ] **Sync** with `bin/sync-blade-optimizer --apply`.

## Acceptance

- `vendor/bin/pest tests/Feature/ClosedLeafCallTest.php` passes. It proves: a closed leaf call emits the direct path; a call with a slot, a forward or a spread keeps the general path; the HTML is byte-equal for literal, bound, `null`, aliased and `class` / `style` keys; expressions run in source order.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- `bin/sync-blade-optimizer --check` exits 0.
- The owner sees: the benchmark case's before and after times in the PR, with exact parity.

## Tradeoffs & risks

- Parity risk: attribute order, `class` merge and escaping must stay byte-equal. The parity tests are the gate.
- More compiler paths to keep in step. Drop the idea if the benchmark shows no gain over noise.

## How to work on this

Start with the benchmark case in [`docs/backlog/P3-2026-12-03-184504-idea-closed-leaf-call-specialization.md`](P3-2026-12-03-184504-idea-closed-leaf-call-specialization.md). If the gain is under noise, archive this file with the number. Else build detection first, then emission, then sync. Run only the new test file: `vendor/bin/pest tests/Feature/ClosedLeafCallTest.php`; then `vendor/bin/pint --test`, `vendor/bin/phpstan analyse` on the changed files, and `bin/sync-blade-optimizer --check`.
