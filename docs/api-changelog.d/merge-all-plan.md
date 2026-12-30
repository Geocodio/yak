#### Which pull requests merge together (2026-12-30)

Additions, so the protocol stays 1.

New field on each entry of `pullRequests` in `GET threads/{thread}/pull-requests`: `mergeAll`, with `isIncluded` (it passed Yak's review, its checks and the reviews it needs, and waits for no other pull request), `waitsFor` (what a ready one must merge after: `#12`, or the name of a part that has no pull request yet; else `null`) and `mergesAfter` (the `rowId` of each open pull request that comes before it, also when all are ready; empty for one that merges by itself). It is `null` once the pull request is merged or closed.

On a main thread the list now also has the pull requests of sub-threads that work in the same repository. `PUT threads/{thread}/pull-requests/order` takes the whole list, and still takes the list without them. `POST threads/{thread}/pull-requests/merge` still leaves them out.

Contract fixture: the regenerated `pull-requests`.
