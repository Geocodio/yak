#### Merge from the desktop menu and richer pull request panel (2026-12-16)

New endpoint, so the protocol stays 1: `POST threads/{thread}/pull-requests/merge` merges the thread's open pull requests in merge order with the person's remembered method, only when every one is clean (judged from stored facts, no GitHub call in the request). It answers 202 `{"status": "merging", "run": ...}` with the run `pull-request.merge-all`, or 409 with `merge_not_clean` (a pull request is draft, blocked, conflicting or failing a required check) or `github_token_needed` (the person has not connected GitHub), and merges nothing, so the app opens the thread instead.

New fields on `GET threads/{thread}/pull-requests`: `hasGitHubToken`, `connectGitHubUrl`, `mergeAllRun`, `reviewerOptions` (teammates with a linked GitHub login who can see the thread), and per pull request `branch`, `isDraft`, `headSha`, `mergeableState`, `hasConflicts`, `requiredChecks`, `optionalFailures`, `yakReview`, `approval`, `merge` and `actionRuns`. `canAskToFix` is also true for a pull request with merge conflicts, and `POST .../{repository}/fix` accepts one.

New refusal codes: `merge_not_clean`, `github_token_needed`.

Contract fixtures: `pull-request-merge`, `error-merge-not-clean`, and the regenerated `pull-requests` and `pull-requests-none`.
