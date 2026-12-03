# perf:blade-parity gets --ignore-comments and parity_ignore_patterns

Date: 2026-12-03 23:03 +0300. Agent: claude.

- **What changed:** perf:blade-parity has the option --ignore-comments: it removes plain HTML comments from both renders with the minifier's rule and keeps the Livewire markers <!--[if ...]--> and <!--[endif]-->. The config key page-performance.parity_ignore_patterns (regex => replacement) normalizes markup that changes on each request. An invalid entry is skipped and named (warning; JSON invalid_ignore_patterns). A failed run with minifyWhitespace(true) on prints a hint.
- **The command:** `php artisan perf:blade-parity / --ignore-whitespace --ignore-comments`
- **When to run it:** Before you turn on the compile tier in an application that uses minifyWhitespace(true) or random element IDs.
- **What it must never do:** Never remove a Livewire morph marker, never stop on an invalid pattern, never run in production.
