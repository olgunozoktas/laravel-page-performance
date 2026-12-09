# The `lw-live-text-input` warning fires on a radio, a checkbox and other inputs that send one request per choice

Created: 2026-12-09 08:05:49
Priority: **P2** (a wrong warning in `perf:audit` tells a developer to slow down a control that is already correct; no data is lost)
GitHub Issue: [#109](https://github.com/olgunozoktas/laravel-page-performance/issues/109)
Tags: bug, back-end
Group: Livewire advice
Need: read from the code on `dev` (7db95ca): both engines warn when `<input` or `<textarea` stands on the line of an unthrottled `wire:model.live` or on one of the 2 lines above it, with no look at the `type` attribute. So `<input type="radio" wire:model.live="choice" value="a">` gets "fires one request per keystroke", but a radio sends one request per click. One such false finding came from one `php artisan perf:audit` run on a Laravel application, out of 1 finding of this rule on the changed lines.
Status legend: `- [ ]` = to do, `- [x]` = implemented

## Context

`php artisan perf:audit` has the rule `lw-live-text-input` (category `livewire`, severity `warn`). It must find a text field that sends one Livewire request per keystroke, and it tells the developer to use `.blur`, `.change` or `.live.debounce.300ms`.

The rule does not read the input's type. These shapes get the warning now, and they must not:

| Shape | Requests | Now | Expected |
|---|---|---|---|
| `<input type="radio" name="plan" value="a" wire:model.live="plan">` | one per click | warn | no finding |
| `<input type="checkbox" wire:model.live="agree">` | one per click | warn | no finding |
| `<input type="range" wire:model.live="volume">` | one per drag step: a debounce helps | warn | warn (keep) |
| `<input type="text" wire:model.live="q">` | one per keystroke | warn | warn (keep) |
| `<input wire:model.live="q">` (no type: text) | one per keystroke | warn | warn (keep) |
| `<textarea wire:model.live="body">` | one per keystroke | warn | warn (keep) |

The text-like types are the default (no `type`), `text`, `search`, `email`, `url`, `tel`, `password`, `number`, and also `range` (it fires during a drag). The choice types that send one request per action are `radio`, `checkbox`, `color`, `file`, `date`, `datetime-local`, `month`, `week`, `time`, `hidden`, `submit`, `button`, `reset` and `image`. A `<select>` is not matched now and stays out.

The rule is in two engines that must give the same findings: PHP `src/Audit/CodeAuditor.php` (about line 237) and Rust `rust/perf-audit/src/rules.rs` (about line 259). `tests/Feature/PerfAuditTest.php` checks that both give the same rule list.

## Context and token budget

- Required context: `src/Audit/CodeAuditor.php`, `rust/perf-audit/src/rules.rs`, `tests/Feature/PerfAuditTest.php`
- Excluded context: the other audit rules, the page sweep (`perf:pages`) and the Blade optimizer: this change does not touch them.
- Estimated context pack: approximately 25k tokens, UTF-8 bytes / 4 over the 3 files named above (estimated, not measured).
- Estimated delivery budget: S, 1 loop cycle and 15k–30k total tokens.
- Measured usage: Unknown until execution; populated from the lease ledger when available.

## Items

- [ ] **Read the input's type in PHP.** In `src/Audit/CodeAuditor.php`, find the `<input …>` tag that holds the `wire:model.live` (the same line or the 2 lines above), read its `type` attribute (quoted with `"` or `'`, any case), and skip the finding when the type is one of the choice types under Context. No `type`, or a text-like type, keeps the warning. A `<textarea>` keeps the warning.
  - Touchpoints: the `lw-live-text-input` block in `CodeAuditor::scan()`.
  - Tests: radio, checkbox and date give no finding; text, no type, `search`, `range` and textarea give one.
- [ ] **Do the same in Rust.** In `rust/perf-audit/src/rules.rs`, use the same type list, so both engines give the same findings for each shape.
  - Touchpoints: the `lw-live-text-input` block and a small helper that reads the type of the tag.
  - Tests: a Rust unit test with the same shapes; the PHP test runs the Rust bridge when the binary is built.
- [ ] **Write the change in `CHANGELOG.md`.** Under the next version, one bullet: `lw-live-text-input` no longer flags a choice input (radio, checkbox, date …), in both engines.

## Acceptance

- A new test in `tests/Feature/PerfAuditTest.php` (or a new file `tests/Feature/LiveTextInputTypeTest.php`) proves each row of the table under Context: `vendor/bin/pest --filter=LiveTextInput` passes.
- When the Rust binary is built, the same test gives the same findings with `engine: 'rust'`.
- `cargo test -p perf-audit` passes with the new unit test.
- The owner sees: `php artisan perf:audit` on a page with a radio group bound by `wire:model.live` prints no `lw-live-text-input` line.

## Tradeoffs & risks

- A tag split over more than 3 lines can hide its `type`: the rule then keeps the warning, as now (a false warning, never a missed one).
- `range` keeps the warning on purpose: a drag sends many requests.

## How to work on this

Start with [`docs/backlog/P2-2026-12-09-080549-live-text-input-warning-on-choice-inputs.md`](P2-2026-12-09-080549-live-text-input-warning-on-choice-inputs.md). Change the PHP engine first, then copy the same type list to the Rust engine. Write the tests only on the owner's request; then run only the new tests: `vendor/bin/pest --filter=LiveTextInput` and `cargo test -p perf-audit <new test name>`. Work on a branch from `dev` and open a PR to `dev`.
