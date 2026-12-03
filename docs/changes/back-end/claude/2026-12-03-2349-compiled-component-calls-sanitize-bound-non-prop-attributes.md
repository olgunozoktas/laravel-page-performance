# Compiled component calls sanitize bound non-prop attributes at the call site

Date: 2026-12-03 23:49 +0300. Agent: claude.

- **What changed:** A compiled component call (strategy 3, no aware stack) to a component with @props that reads $attributes now wraps each bound non-prop value in sanitizeComponentAttribute() at the call site and passes no $__boundKeys list, so the runtime sanitization loop does not run. A call with a {{ $attributes }} spread, a forwarded :attributes, a repeated key, or a component without @props or without $attributes keeps the general path. New class src/Blade/CallSiteSanitization.php; AttributePhpEmitter::compile() got $rawKeys. New benchmark case blade.bound-attrs-leaf (-4.9%); blade.card-class-merge -6.6%. Shared with laravel-blade-optimizer through bin/sync-blade-optimizer.
- **The command:** `php -d opcache.enable_cli=1 artisan perf:benchmark --suite=blade --only=bound-attrs-leaf`
- **When to run it:** After a change to AttributePhpEmitter, BladeCompiler strategy 3 or CallSiteSanitization: compare the case time and its SHA-256 parity; then run bin/sync-blade-optimizer --check.
- **What it must never do:** Never sanitize a @props key or its kebab-case form at the call site, never use the call-site path with an aware stack, a spread, a forward or a repeated key, and never change the HTML that stock Blade prints.
