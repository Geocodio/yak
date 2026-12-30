#### Second tries in the review status (2026-12-28)

Additions under spec 10.3, so the protocol stays 1.

In the `status` of a review, `counts` also has `retries`: how many of the `total` items had a fix before that did not work, and `asked`: how many are a fix that a person wants reverted or made another way. `stop.reason` is now `returned` only when two fixes did not solve a finding and nothing else is left to fix. Before, it was `returned` after one fix, also with other findings open.
