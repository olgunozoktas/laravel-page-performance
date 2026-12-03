# Livewire 4 Islands And Lazy-Load Advisor In The Page Sweep

Created: 2026-12-03 18:45:01
Priority: **P2** (it builds on data that the sweep already collects, and Livewire pages are the main users of this package; not P1 because the gain is an estimate)
GitHub Issue: [#71](https://github.com/olgunozoktas/laravel-page-performance/issues/71)
Tags: idea, go, back-end
Approved: 2026-12-03
Group: Livewire advice
Need: not measured: on a real Livewire 4 application, record with `php artisan perf:pages --json` how many components have one region that takes most of the render time while an action changes another region; the idea is worth it when such components exist on the changed pages.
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

- [ ] **Measure first.** Run `php artisan perf:pages --json` on a real Livewire 4 application and record the candidate count in this file's `Need:` line.
- [ ] **Add a finding** `livewire-lazy-candidate` in `src/Report/Extractors/LivewireFindingExtractor.php`: a component below the fold, or with a render time over a configured threshold, that the first response does not need.
- [ ] **Add a finding** `livewire-island-candidate`: a component whose action round-trips re-render a large region that the action does not change. Read the action timings and the payload sizes that the sweep has.
- [ ] **Keep it a characteristic, not a defect**: the app owner decides. Each finding names the component, the measured time and size, and the Livewire attribute or directive to try.
- [ ] **Document** both findings in `README.md` (the diagnosis vocabulary) and in the package's agent skill.

## Acceptance

- `vendor/bin/pest tests/Feature/LivewireIslandsAdvisorTest.php` passes. It proves: a slow, unchanged region gives `livewire-island-candidate`; a fast component gives nothing; a component that the first paint needs gives no lazy finding.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- The owner sees: `php artisan perf:pages` lists the candidates on a Livewire page, with the time and size that made each one a candidate.

## Tradeoffs & risks

- False candidates make noise: the thresholds must be config values, and the finding must be a characteristic.
- Islands change component behaviour (state per region). The advisor only advises; it never changes the app.
- Livewire 3 has no native islands: skip the island finding when the installed Livewire major version is below 4.

## How to work on this

Start with the measurement in [`docs/backlog/P2-2026-12-03-184501-idea-livewire-islands-advisor.md`](P2-2026-12-03-184501-idea-livewire-islands-advisor.md). Then plan it with `/backlog-plan` (size M): first the lazy finding (simpler data), then the island finding. Read the `livewire-reference` skill pages on islands and `#[Lazy]` before the first line. Run only the new test file: `vendor/bin/pest tests/Feature/LivewireIslandsAdvisorTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files.
