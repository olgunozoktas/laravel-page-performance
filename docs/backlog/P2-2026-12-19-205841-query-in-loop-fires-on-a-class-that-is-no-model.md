# `php-query-in-loop` reports a `find()` or a `refresh()` of a class that is no model

Created: 2026-12-19 20:58:41
Priority: **P2** (a false finding with the severity `error` makes `perf:audit` exit 1 on code that runs no query; no data is lost)
GitHub Issue: [#112](https://github.com/olgunozoktas/laravel-page-performance/issues/112)
Tags: bug, back-end
Group: Static auditor
Need: read from the code on `dev` (v0.13.3): the static branch skips 14 known class names and reports every other class, and the instance branch reads only the method name. Both shapes under Context gave a finding in a `php artisan perf:audit` run.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

The rule `php-query-in-loop` must find a database read or write in a loop. It looks at the method name and never at the class, so these shapes get an `error`:

```php
// 1. A static find() that reads config and no table.
foreach ($slugs as $slug) {
    $shops[] = ShopCatalog::find($slug);
}

// 2. A refresh() of an injected service that sends an HTTP request.
public function handle(PriceLists $lists): int
{
    foreach ($this->shops as $shop) {
        $lists->refresh($shop);
    }
}
```

| Shape | Now | Expected |
|---|---|---|
| `ShopCatalog::find($slug)`, the class is in the application and extends no model | error | no finding |
| `$lists->refresh($shop)`, `$lists` is a parameter or a property typed with a class that extends no model | error | no finding |
| `Post::find($id)`, `DB::table('posts')` | error | error (keep) |
| `$post->refresh()`, `$post` has no type in the file or has a model type | error | error (keep) |
| `Unknown::find($id)`, the class cannot be resolved | error | error (keep) |

The rule is in two engines that must give the same findings: PHP `src/Audit/PhpCodeRules.php` and Rust `rust/perf-audit/src/php_rules.rs`.

## Context and token budget

- Required context: `src/Audit/PhpCodeRules.php`, `rust/perf-audit/src/php_rules.rs`, `rust/perf-audit/src/php_rules_tests.rs`, the tests that name `php-query-in-loop` (`grep -rln "php-query-in-loop" tests`)
- Excluded context: the Blade and Livewire rules, `perf:pages`, the Blade optimizer
- Estimated context pack: approximately 25k tokens (estimated, not measured)
- Estimated delivery budget: S, 1 loop cycle and 20k–40k total tokens
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] **Find the classes that are no model.** From the audited files, build one list of the classes that the application declares, each with its parent. A class whose parent chain inside the list ends without `Model`, `Authenticatable`, `Pivot` or a class outside the list is no model.
  - Tests: a class with no parent is no model; a class that extends `Model`, or extends a base model of the application, is a model; a class that extends a package class stays unknown.
- [ ] **Use the list in the static branch.** `Name::find()` and the other methods of `LOOP_DB_STATIC_METHODS` give no finding when `Name` (through the `use` lines and the namespace of the file) is no model.
- [ ] **Use the list in the instance branch.** For `$var->method()` and `$this->prop->method()`, read the type of the parameter or the property in the same file. A type that is no model gives no finding. No type keeps the finding.
- [ ] **Do the same in Rust,** with the same list and the same rules.
- [ ] **Write the change in `CHANGELOG.md`:** `php-query-in-loop` no longer reports a class of the application that is no model, in both engines.

## Acceptance

- `vendor/bin/pest --filter=QueryInLoopClass` passes with a new test for each row of the table under Context.
- When the Rust binary is built, the same test gives the same findings with `engine: 'rust'`.
- `cargo test -p perf-audit` passes with the new unit test.
- The owner sees: `php artisan perf:audit` exits 0 on an application whose only finding was one of the first two shapes.

## Tradeoffs & risks

- A service that is no model and runs a query inside its method gets no finding any more. The rule never saw such a query for another method name, so this loses little; `perf:pages` counts the real queries.
- A class that the audit cannot resolve keeps the finding: a false warning is better than a missed query.

## How to work on this

Start with [`docs/backlog/P2-2026-12-19-205841-query-in-loop-fires-on-a-class-that-is-no-model.md`](P2-2026-12-19-205841-query-in-loop-fires-on-a-class-that-is-no-model.md). Change the PHP engine first, then copy the rules to the Rust engine. A change to this package gets its tests: write them, run them, and break the new guard once. Work on a branch from `dev`, and open a PR to `dev`.
