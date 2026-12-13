#### Pull requests whose checks never answered (2026-12-13)

Additions, so the protocol stays 1.

When CI never answers for the last commit of a pull request, Yak no longer calls it ready. `ciStatus` of an entry in `pullRequests` of a `GET threads` row has the new value `no_answer`; `none` now means only that the repository has no checks. The sub-thread it belongs to has the `state` `failed` with the `stateText` "No answer from CI".

In `GET threads/{thread}/pull-requests` each pull request has the new key `hasUnansweredChecks`, and `state` has the new value `no_answer`, with a banner that names the repositories. `ci` stays null for such a pull request. A client that does not know the value shows the banner.

The fixture `pull-requests` carries the new key.
