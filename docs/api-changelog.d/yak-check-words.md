#### Yak checks, people review (2026-12-30)

No removed or renamed fields, state keys or enum values, so the protocol stays 1. Texts that a person reads now say "check" for what Yak does with a pull request and "CI" for the tests. Show them as they come, and do not compare them.

`stateLine` of a thread row and `stateText` of a sub-thread:

| Before | Now |
|---|---|
| "Yak reviewing" | "Yak is checking" |
| "Checks running" | "CI is running" |
| "Checks passed · your review" | "CI passed · your review" |
| "Checks failed" | "CI failed" |
| "Review findings open" | "Yak found problems" |
| "Fixing review feedback" | "Fixing feedback" |

The label of the state `checks_running` is now "CI is running" instead of "Checks running". A server from before this change still sends the old texts.

The check that Yak posts on a commit is named "Yak check" instead of "Yak review", so the list of CI checks of a pull request can name either.

The `title` and `body` of the banner in `GET threads/{thread}/pull-requests` use the same words, for example "does not depend on this CI job" instead of "does not depend on this check".

Each row of `GET threads/{thread}/pull-requests` has three new keys in `approval`: `isOwn` (the person opened the pull request), `isAskedOfYou` (their review is asked for) and `selfReview` (`current`, `older` or `none`: their self-review is of the newest commit, of an older one, or missing). `canMarkReviewed` stays.
