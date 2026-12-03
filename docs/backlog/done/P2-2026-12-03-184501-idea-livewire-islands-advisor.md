# Livewire 4 Islands And Lazy-Load Advisor In The Page Sweep

Created: 2026-12-03 18:45:01
Priority: **P2** (it builds on data that the sweep already collects, and Livewire pages are the main users of this package; not P1 because the gain is an estimate)
GitHub Issue: [#71](https://github.com/olgunozoktas/laravel-page-performance/issues/71)
Done: 2026-12-04 — branch `feat/livewire-lazy-candidate`: characteristic `livewire-lazy-candidate` (`src/Report/Extractors/LivewireLazyCandidateExtractor.php`, config `livewire_lazy.min_ms` and `livewire_lazy.ignore`); the island finding moved to a new idea item because the sweep measures no actions; next release after v0.12.0
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Livewire advice
Need: measured 2026-12-03 23:57+03:00 with `php artisan perf:pages --as=1 --repeat=3 --no-html-audit --json` on a Laravel + Livewire 4 application (PHP 8.4.28, `APP_DEBUG=true`, Livewire phase timing on): 132 pages answered, 118 with Livewire; 9 pages have a nested child that takes 75-92% of its parent's render (13-56 ms; 4 distinct children). The sweep measures no actions (its report says "Not measured: ... mutations"), so the island candidate cannot be measured from sweep data.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- `perf:pages` already measures each Livewire component: render time, snapshot size and property breakdown (`src/LivewireProfile.php`, `src/Report/Extractors/LivewireFindingExtractor.php`).
- Livewire 4 has native islands (`@island`) and lazy loading (`#[Lazy]`). An island lets an action re-render only its own region; a lazy component moves its render out of the first response.
- The sweep does not yet tell the app owner which component is a candidate for an island or for lazy loading.
- A code review on 2026-12-03 estimated about 50 ms of server work saved per eligible interaction. That number is an estimate, not a measurement.

## Context and token budget

- Required context: `src/Report/Extractors/LivewireFindingExtractor.php`, `src/LivewireProfile.php`, `src/PageMeasurer.php`, the `livewire-performance` and `livewire-reference` agent skills (islands and lazy loading)
- Excluded context: the Blade compiler (`src/Blade/`) and the HTTP middleware: the advisor reads sweep data only.
- Estimated context pack: approximately 6.3k tokens for the three source files, UTF-8 bytes / 4 (25,262 bytes measured 2026-12-03), plus the skill pages.
- Estimated delivery budget: M, 30k–80k total tokens over 2–3 loop cycles.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [x] **Measure first.** Run `php artisan perf:pages --json` on a real Livewire 4 application and record the candidate count in this file's `Need:` line.
- [x] **Add a finding** `livewire-lazy-candidate` in `src/Report/Extractors/LivewireFindingExtractor.php`: a component below the fold, or with a render time over a configured threshold, that the first response does not need. Built as its own extractor `src/Report/Extractors/LivewireLazyCandidateExtractor.php`: a nested child with at least 25% of its parent's render and at least `livewire_lazy.min_ms` (default 20 ms). The sweep cannot see the fold, so `livewire_lazy.ignore` lists the children that the first paint needs.
- Moved to [`P3-2026-12-04-000500-idea-livewire-island-candidate-from-action-timings.md`](../P3-2026-12-04-000500-idea-livewire-island-candidate-from-action-timings.md): **Add a finding** `livewire-island-candidate`: a component whose action round-trips re-render a large region that the action does not change. Read the action timings and the payload sizes that the sweep has.
- [x] **Keep it a characteristic, not a defect**: the app owner decides. Each finding names the component, the measured time and size, and the Livewire attribute or directive to try.
- [x] **Document** the lazy finding in `README.md` (the diagnosis vocabulary) and in the package's agent skill (the island finding is documented with its new item).

## Acceptance

- `vendor/bin/pest tests/Feature/LivewireLazyCandidateTest.php` passes (the island part moved to a new item, so the test file has this name). It proves: a dominant child over the threshold gives `livewire-lazy-candidate` with its time, share and parent; a child under `min_ms` or under 25% gives nothing; a child in `livewire_lazy.ignore` gives nothing; the finding is a characteristic, never a defect.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- The owner sees: `php artisan perf:pages` lists the candidates on a Livewire page, with the time and size that made each one a candidate.

## Tradeoffs & risks

- False candidates make noise: the thresholds must be config values, and the finding must be a characteristic.
- Islands change component behaviour (state per region). The advisor only advises; it never changes the app.
- Livewire 3 has no native islands: skip the island finding when the installed Livewire major version is below 4.

## How to work on this

Start with the measurement in [`docs/backlog/P2-2026-12-03-184501-idea-livewire-islands-advisor.md`](P2-2026-12-03-184501-idea-livewire-islands-advisor.md). Then plan it with `/backlog-plan` (size M): first the lazy finding (simpler data), then the island finding. Read the `livewire-reference` skill pages on islands and `#[Lazy]` before the first line. Run only the new test file: `vendor/bin/pest tests/Feature/LivewireIslandsAdvisorTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files.
