# Changes

The project's agent file is right when this file does not agree with it.

Each change has one dated file: `docs/changes/<area>/<agent>/<YYYY-MM-DD>-<HHMM>-<slug>.md`. An agent file
(`AGENTS.md`, `CLAUDE.md`, …) never holds a change.

- `<area>`: the part that changed: `front-end`, `back-end`, `server`, `backlog`, `api`, `docs`, `agent-files`, or a
  feature such as `navbar`.
- `<agent>`: the agent that made the change: `claude`, `codex`, `grok`, `gemini` or `cursor`.
- Each file says what changed, the exact command to run, when to run it, and what it must never do.
- `history/` holds the change lists from before this folder, moved word for word.

Write a new file by hand, with the four parts above. The newest file has the latest date in its name.
