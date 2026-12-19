#### Review status and "Tell me when ready" (2026-12-19)

Additions under spec 10.3, so the protocol stays 1.

New fields on `GET threads/{thread}/pull-requests`, per pull request:

- `reviewStatus`, `null` on a merged or closed pull request, else where Yak's review stands: `key` (open), `tone` (`idle`, `work`, `you`, `good`), `counts` (`done`, `total`, `questions`, `stuck`, `replies`, `toFix`, `newCommits`, `round`), `at`, `reason`, `blockers` (`kind`, `name`) and `hasOpenQuestion`. A client shows an unknown `key` by its `tone`.
- `armedMerge.tellsOnly`: `true` when the person only asked to be told. Yak then never merges it.

New `reason` of an armed merge: `ready`, with `state` `cancelled`: the pull request is ready and Yak did not merge it.
