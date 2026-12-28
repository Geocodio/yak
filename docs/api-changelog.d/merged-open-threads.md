#### An open thread can be merged (2026-12-27)

No new fields, so the protocol stays 1. `viewerState` of a `GET threads` row says `merged` in one more case, and `stateLine` has one new line.

- **`viewerState: "merged"`** is now also the state of a thread that is still open (`status` is not `closed`), once at least one of its pull requests merged, none is open and nothing is left to do. Its `stateLine` is "Merged", or "2 merged, 1 closed" when some were closed without a merge. Before, such a thread said `your_turn`. It can be dusty like every other open thread.
- **`stateLine: "Still to do: ..."`** stands on a thread in `your_turn` whose pull requests merged while Yak noted work that is left, with that work after the colon.

A client that puts `merged` rows in a group of their own needs no change.
