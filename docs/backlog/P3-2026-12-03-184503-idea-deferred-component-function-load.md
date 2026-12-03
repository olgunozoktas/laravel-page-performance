# Defer A Component's Function Load When Every Call Is Conditional

Created: 2026-12-03 18:45:03
Priority: **P3** (a micro gain per skipped component; the gain is an estimate)
GitHub Issue: [#74](https://github.com/olgunozoktas/laravel-page-performance/issues/74)
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Blade optimizer
Need: not measured: add a `bin/benchmark --suite=blade` case with a view whose components sit in `@if` branches that are false, and compare the time with and without the hoisted load; the idea is worth it when the gain is more than noise (about 3%).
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

- [ ] **Measure first.** Add the benchmark case with conditional components to `src/Benchmark/Cases/`, run `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=9`, and write the number into this file's `Need:` line.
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
