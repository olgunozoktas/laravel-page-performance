# Port the 7 `PhpCodeRules` plain-PHP static rules to the native Rust `perf-audit` binary

GitHub Issue: [#64](https://github.com/olgunozoktas/laravel-page-performance/issues/64)
Created: 2026-12-03 (UTC)
Priority: **P2**
Tags: idea, go, back-end, performance
Approved: 2026-12-03
Group: Static auditor
Need: measured 2026-12-03 05:00+03:00 via `php -d opcache.enable_cli=1 bin/benchmark --runs=5` — `audit.php-code-rules` took `45.623 ms` CPU (`91.25 us/op`) across 500 synthetic PHP files in pure PHP, while the Rust `perf-audit` binary currently scans only the 22 Blade/Livewire/Alpine rules and forces `RustAuditorBridge` to run a second pure-PHP pass for the 7 `PhpCodeRules` rules on every `perf:audit` invocation.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `v0.11.0` added 7 token-verified plain-PHP performance rules (`php-query-in-loop`, `php-cache-in-loop`, `php-http-in-loop`, `php-unbounded-get`, `php-collection-count`, `php-env-outside-config`, `php-job-missing-without-relations`) in `src/Audit/PhpCodeRules.php` + `src/Audit/PhpLoopTracker.php`.
- When the compiled Rust `perf-audit` binary is present, `RustAuditorBridge` invokes Rust for the 22 legacy rules and then walks `app/` again in PHP to merge `PhpCodeRules` findings, leaving a ~2x–5x wall-time overhead on multi-thousand-file Laravel applications.
- Porting the 7 rules (including semi-reserved keyword handling, chunk-loop batch allowances, and model-eligible `::all()` guards) into `rust/perf-audit/src/` keeps 100% PHP/Rust rule parity inside one single-pass multi-core directory walk.

## Items

- [ ] Implement a lightweight PHP lexer/loop-tracker module in `rust/perf-audit/src/php_rules.rs` matching `PhpLoopTracker` and `PhpCodeRules` (all 7 rules, identical rule IDs, severities, and line numbers).
- [ ] Emit all 29 rules natively from `rust/perf-audit` (`v0.3.0`) and skip the duplicate PHP `PhpCodeRules` pass in `RustAuditorBridge` when the binary reports version `>= 0.3.0`.
- [ ] Add a PHP-vs-Rust parity test in `tests/Feature/RustAuditV2AndRulesTest.php` asserting `0` diffs across all 29 rules including `function for(...)`, `do ... while (...);`, `array_chunk` bulk inserts, and non-Model `::all($arg)`.

## Acceptance

- `cargo test --manifest-path rust/perf-audit/Cargo.toml` passes all unit tests covering the 7 plain-PHP rules.
- `./vendor/bin/pest tests/Feature/RustAuditV2AndRulesTest.php` passes with `0` PHP/Rust diffs across all 29 rules.
- The owner sees: `php artisan perf:audit` runs all 29 rules in one native Rust pass without a second PHP scan.
