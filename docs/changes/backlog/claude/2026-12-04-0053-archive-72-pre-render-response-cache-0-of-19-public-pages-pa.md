# archive #72 pre-render response cache: 0 of 19 public pages pass the refusal list

Date: 2026-12-04 00:53 +0300. Agent: claude.

- **What changed:** The idea #72 (a pre-render response cache for versioned public pages) moved to docs/backlog/archive/. On 2026-12-04 a `perf:pages` sweep of 19 public pages of a real Livewire application gave render medians of 42-314 ms, but each page carries a `wire:snapshot` and Livewire's `no-store`. The cache must refuse a `wire:snapshot`, so it would store 0 of 19 pages. The issue closes as not planned. No code changed.
- **The command:** `php -d opcache.enable_cli=1 artisan perf:pages --repeat=5 --no-html-audit --json` (as a guest), then read the `snap` and `diagnosis` columns of the public pages.
- **When to run it:** Before you open the idea again: count the public pages with `snap` 0 and no CSRF token, and their render medians.
- **What it must never do:** Never store a response body that carries a `wire:snapshot`, a CSRF token, a cookie or a CSP nonce in a shared cache.
