# Dev tooling moves to Pest 5 and PHPUnit 13 on PHP 8.4

Date: 2026-12-03 21:48 +0300. Agent: claude.

- **What changed:** require-dev: pestphp/pest ^4.0|^5.3 and pestphp/pest-plugin-laravel ^4.0|^5.0. On PHP 8.4 Composer installs Pest 5.3.7 (PHPUnit 13.4.7); on PHP 8.3 it keeps Pest 4. The package's runtime requirements do not change.
- **The command:** `composer update --with-all-dependencies on PHP 8.4, then vendor/bin/pest --version (expect 5.x)`
- **When to run it:** When a contributor sets up the package for development.
- **What it must never do:** Never raise the package's own php requirement for this: Pest is a dev dependency only.
