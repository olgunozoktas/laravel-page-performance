# perf-audit 0.3.0 runs the 7 plain-PHP rules natively; the bridge skips its PHP pass when the binary reports php_rules

Date: 2026-12-04 00:26 +0300. Agent: claude.

- **What changed:** The Rust binary rust/perf-audit (version 0.3.0) runs the 7 plain-PHP rules of src/Audit/PhpCodeRules.php itself, with its own PHP tokenizer (src/php_lexer/), loop tracker (src/php_loop_tracker.rs) and rule module (src/php_rules.rs, src/php_text.rs). Its JSON has "version" and "php_rules":true. RustAuditorBridge::scan() then returns the Rust result without the second PHP pass; a binary without php_rules still gets the PHP pass. A single file as the scan root now keeps its full path in the Rust output, as CodeAuditor writes it. Measured 2026-12-04 on a 2,773-file app: 509.3 ms to 30.6 ms median, same 1,240 findings.
- **The command:** `bash bin/build-rust.sh`, then `php artisan perf:audit`
- **When to run it:** After an update of the package, rebuild the binary to get the native PHP rules; perf:audit picks the binary automatically.
- **What it must never do:** Never give a finding that the PHP rules do not give: each field (file, line, rule, category, severity, message, snippet) must match PhpCodeRules. A change to PhpCodeRules or PhpLoopTracker needs the same change in the Rust port, and the parity test in tests/Feature/RustAuditV2AndRulesTest.php.
