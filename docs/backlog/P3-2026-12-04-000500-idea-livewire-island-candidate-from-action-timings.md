# Livewire Island Candidates From Measured Action Round-Trips

Created: 2026-12-04 00:05:00
Priority: **P3** (it needs a new measurement path first; the gain per interaction is an estimate)
GitHub Issue: [#89](https://github.com/olgunozoktas/laravel-page-performance/issues/89)
Tags: idea, back-end
Group: Livewire advice
Need: measured 2026-12-03 23:57+03:00 with `php artisan perf:pages --as=1 --repeat=3 --no-html-audit --json` on a Laravel + Livewire 4 application: the sweep measured 132 GET pages and no action (its report says "Not measured: ... mutations"), so there is no data yet to find a component whose action re-renders a large region that the action does not change. First measure action round-trips: add a way to time Livewire update requests, then count such components.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

- Livewire 4 islands (`@island`) let an action re-render only its own region of a component. A component whose action changes one small region while the render of the whole component is slow is a candidate.
- `perf:pages` measures GET pages only. `LivewireProfile` already records the `call` phase and the `render` phase of each component (Livewire fires a `profile` event around each action call), but only a Livewire update request runs an action, and the sweep sends none.
- `perf:requests` measures configured requests (any method, headers, a JSON body). A Livewire update request needs a valid snapshot and checksum from a rendered page, so a static request entry cannot replay it.
- This item split from [#71](https://github.com/olgunozoktas/laravel-page-performance/issues/71), which shipped the lazy-load candidate (`livewire-lazy-candidate`) from GET sweep data.

## Context and token budget

- Required context: `src/LivewireProfile.php`, `src/ComponentTiming.php`, `src/Span.php`, `src/Console/MeasureRequests.php`, `src/Report/Extractors/LivewireLazyCandidateExtractor.php` (the pattern for a new characteristic), the `livewire-reference` agent skill (islands).
- Excluded context: the Blade compiler (`src/Blade/`) and the HTTP middleware.
- Estimated delivery budget: M, 30k-80k total tokens over 2-3 loop cycles, after the measurement path exists.
- Measured usage: Unknown until execution.

## Items

- [ ] **Measure first.** Add a way to run one Livewire action after a page render in the sweep (for example a config entry `route.name => [component => [method, ...]]` that the sweep calls with the snapshot of the rendered page, rolled back), and record the `call` and `render` times of each component. Write the number of components whose render is slow while the action is fast into this file's `Need:` line.
- [ ] **Add a characteristic** `livewire-island-candidate` (never a defect): a component whose action round-trip re-renders for at least a configured time while the action call itself is short. Name the component, the action, both times, and the hint to try `@island` around the changed region.
- [ ] **Skip it below Livewire 4**: Livewire 3 has no native islands.
- [ ] **Document** it in `README.md` (the diagnosis vocabulary) and in the package's agent skill.

## Acceptance

- `vendor/bin/pest tests/Feature/LivewireIslandCandidateTest.php` passes. It proves: a slow render after a fast action gives `livewire-island-candidate`; a fast render gives nothing; an installed Livewire major version below 4 gives nothing; the finding is a characteristic, never a defect.
- Each guard is broken in a `proof-copy run` copy, and a named test fails.
- The owner sees: `php artisan perf:pages` lists the island candidates with the action and both times.

## Tradeoffs & risks

- An action changes data: the measured action must run inside a rolled-back transaction, as `perf:requests` does, and never on production.
- Islands change component behaviour (state per region). The advisor only advises.
- If the measurement finds no candidates on real applications, archive this item with the number.

## How to work on this

Start with the measurement path; without it there is no data to judge the idea. If the count is zero on a real application, archive this file with the number. Run only the new test file: `vendor/bin/pest tests/Feature/LivewireIslandCandidateTest.php`; then `vendor/bin/pint --test` and `vendor/bin/phpstan analyse` on the changed files.
