#### What a merge does to the thread (2026-12-25)

Additions, so the protocol stays 1.

New field on `GET threads/{thread}/pull-requests`: `afterMerge`, with `remainingWork` (what the agent says is still to do in the thread, or `null`), `staysOpenBecause` (the work besides these pull requests that holds the thread open, or `null`) and `otherOpenPullRequests` (how many open pull requests of the family are not in the list, because each merges in its own sub-thread). New field on an armed merge: `keepsOpen`, `true` or `false` when the person chose what happens to the thread, else `null`.

`POST threads/{thread}/pull-requests/merge` takes no choice: the thread stays open while `remainingWork` is set, and since 2026-12-29 Yak starts a turn on that work after the last merge.

Contract fixtures: the regenerated `pull-requests` and `pull-requests-none`.
