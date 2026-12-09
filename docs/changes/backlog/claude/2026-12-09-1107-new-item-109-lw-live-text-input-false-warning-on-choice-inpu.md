# New item #109: lw-live-text-input false warning on choice inputs

Date: 2026-12-09 11:07 +0300. Agent: claude.

- **What changed:** a new P2 backlog item, [`docs/backlog/P2-2026-12-09-080549-live-text-input-warning-on-choice-inputs.md`](../../../backlog/P2-2026-12-09-080549-live-text-input-warning-on-choice-inputs.md) ([#109](https://github.com/olgunozoktas/laravel-page-performance/issues/109)), group "Livewire advice": the rule `lw-live-text-input` must skip a radio, a checkbox and other choice inputs in both engines.
- **The command:** `backlog-sweep --ready` lists the item when it is ready.
- **When to run it:** before an agent picks the next backlog item.
- **What it must never do:** the item changes no code; the fix must never drop the warning for a text-like input, `range` or `textarea`.
