#### Which checks failed (2026-12-23)

Additive, so the protocol stays 1.

`blockers` in `reviewStatus` of `GET threads/{thread}/pull-requests` now holds one entry of `kind` `checks` for each failed check, not one for all of them. `name` is the name of the check, and the new `url` is its page on GitHub, or the checks tab of the pull request when Yak does not know that page. When nobody knows which checks failed, there is still a single entry with `name` `null` and no `url`.

A client that counts blockers counts all `checks` entries as one. Other kinds have no `url`.
