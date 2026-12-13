#### One state for a sub-thread, and who it waits for (2026-12-13)

Additions, so the protocol stays 1.

Each sub-thread row in `children` of a `GET threads` row, and the single-row answers for a sub-thread, have two new keys. `state` is the state of the sub-thread on the plan board: `planned`, `starting`, `waiting`, `working`, `needs_you`, `checks`, `ready`, `merged`, `closed`, `failed`, `stopped` or `done`. `stateText` says it in words, such as "Checks are running" or "Asks Jane". Both are made for the person who asks: the same question is `needs_you` for the person it is for and `waiting` for everyone else. `stackState` stays as it is and keeps its values. A client treats a `state` it does not know as absent and falls back to `stackState`.

`stackState`, and `state` in `GET threads/{thread}/stack`, are `working` while a turn or a helper runs, also when an earlier turn of the sub-thread left a result or a failure.

`needsYouReason` has three new values: `connection` (a sign-in the thread waits for), `choice` (a pick between options) and `plan` (a plan that waits for its start). A client that does not know a value shows `needsYouLabel`. The label of a main thread names the sub-thread and what it needs when only one needs the person: "Website asks you", "Website: Pick a page", "Docs: Decide as co-owner". A sub-thread whose `state` is `merged`, `closed` or `stopped` has no `needsYouReason`, also when a question in it was never answered.

`isFailed` is also true when the latest request of a thread failed after its work was done, or ended with an error. It is false as soon as a new turn starts, and for a sub-thread also when the checks of its commits pass after the failure.

The fixture `threads-children` carries the new keys.
