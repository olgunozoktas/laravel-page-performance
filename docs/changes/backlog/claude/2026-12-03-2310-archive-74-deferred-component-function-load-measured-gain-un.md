# archive #74 deferred component function load: measured gain under noise

Date: 2026-12-03 23:10 +0300. Agent: claude.

- **What changed:** The idea #74 (defer a component's function load when every call is conditional) moved to docs/backlog/archive/. A paired A/B measurement on 2026-12-03 gave 81 ns saved per render (2.72%) on a 2963 ns view, under the noise limit of about 3%. The issue closes as not planned. No code changed.
- **The command:** `php -d opcache.enable_cli=1 bin/benchmark --suite=blade --runs=9`
- **When to run it:** Before you open the idea again: measure a view with components in false `@if` branches first.
- **What it must never do:** Never build the deferred guard without a measured gain over noise.
