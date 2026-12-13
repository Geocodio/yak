#### Choices between two pages (2026-12-13)

No new routes, so the protocol stays 1. A decision payload gains `kind` (`"conflict"` as before, or `"choice"`) and `titles` (`null`, or `{a, b}` for a choice). For a choice the decision is in the `variants` state and `variants` holds the paths of the two shared files; `file` is the first one. A pick settles it as for any other decision. Clients that do not know `kind` can show a choice like a decision with two variants.

The contract fixture `events/decision` shows `kind: "conflict"` and `titles: null`.
