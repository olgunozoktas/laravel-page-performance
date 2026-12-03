# perf:pages reports livewire-lazy-candidate for a dominant nested Livewire child

Date: 2026-12-04 00:05 +0300. Agent: claude.

- **What changed:** New characteristic livewire-lazy-candidate (never a defect), from src/Report/Extractors/LivewireLazyCandidateExtractor.php in the default FindingCollector: a nested Livewire child that took at least 25% of its parent render and at least page-performance.livewire_lazy.min_ms (default 20, env PAGE_PERFORMANCE_LIVEWIRE_LAZY_MIN_MS). It names the child, its time, its share, the parent, and the hint to try <livewire:name lazy /> or #[Lazy]. Children that the first paint needs go in page-performance.livewire_lazy.ignore. README and the package skill list it.
- **The command:** `php -d opcache.enable_cli=1 artisan perf:pages`
- **When to run it:** On a local or staging run with APP_DEBUG=true (Livewire phase timing), before you decide to lazy-load a heavy child.
- **What it must never do:** Never report it as a defect, never change the application, and never name a child listed in livewire_lazy.ignore.
