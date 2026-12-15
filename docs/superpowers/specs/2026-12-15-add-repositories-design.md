# Add repositories: bulk picker and setup progress

The mockup was approved on 2026-12-15.

## Why

Teams with many GitHub repositories want most of them on Yak. Today the add page takes one repository at a time, hides which repositories are not on Yak yet, and failed silently when a hidden guessed Sentry project was already taken (fixed in #490). The page should make it easy to find the missing repositories and add several at once, each with or without PR review.

## Goals

- One page lists every repository the GitHub App can see that is not on Yak yet.
- Select several, choose PR review per repository, add them in one step.
- Every failure is visible and names its reason; one bad repository never blocks the others.
- After adding, a progress page shows each repository's setup state.

## Non-goals

- The first-run onboarding redesign (later).
- Previews, path excludes and Claude account at add time: they stay on each repository's settings page.
- A manual "add by Git URL" path for non-GitHub repositories. The current page's Git URL field is never editable once a GitHub repo is picked, and every repository goes through the GitHub App. (Builder: if a non-GitHub path exists today in `store`, keep the endpoint working; the UI drops it.)

## Approaches considered

1. **One bulk page plus a progress page (picked).** A list of addable repositories with checkboxes, per-row review switch, expandable per-row details, a sticky add bar; one POST creates all valid repositories.
2. Keep the single-repo form and add a "Add another" loop. Fewer changes, but does not solve discovery or bulk.
3. A multi-step wizard (pick, configure, confirm). More clicks for the common case where defaults are right.

## Design

### Pick page (`Repositories/Create`, route `repos.create`)

- Server sends the addable repositories as a deferred Inertia prop (from the cached installation list used by `GitHubRepoSearchController`; extract the shared logic so both use it). Each row: id, fullName, name, description, defaultBranch, cloneUrl, private, language, pushedAt, archived. Also the total count of repositories already on Yak, and an `error` string when GitHub cannot be reached (shown in place of the list, with the health page link).
- `listInstallationRepositories` also returns `archived`.
- Filters (client side): **Active** (default: not archived and pushed within 365 days), **All**, **Selected**. Each shows a count. Search matches name and description. Empty state: "No repositories match …".
- Table columns: checkbox, repository (name, Public badge or lock, language, Sentry guess chip, description one line), last push (relative), CI, Review PRs switch (only on selected rows), expand chevron. A select-all checkbox selects the rows shown.
- Newly selected rows default to PR review **on**.
- CI: detected when a row is selected (client calls `repos.github-detect`, shows "Detecting…" then the result). If detection has not finished at submit, the server detects it.
- Sentry: the existing `guessSentryProject` (from #490, skips linked projects) prefills each row's Sentry projects.
- Expanded row: display name, default branch, description, CI select, Sentry projects multi-select. Per-row errors from the server show inside the row and expand it.
- Side panel "For every repository you add": "Review the pull requests that are open now" (default on, only acts on repos with review on) and "Responsible person" (default: the current user; options from `options.users`, plus nobody). Two info lines: setup explanation, and where the other settings live.
- Sticky bottom bar: "N repositories selected · PR review on X of N", Clear selection, primary "Add N repositories" (disabled at 0, pending while posting).
- Footer line: the GitHub App only sees granted repositories, with a link to change access (the installation settings URL if known, else the GitHub App settings page).

### Store (bulk)

- New action `POST repos/bulk` (`repos.bulk-store`) with `repositories: [{selected_github_repo, selected_github_repo_id, name, description, default_branch, ci_system?, sentry_projects[], pr_review_enabled}]`, plus batch `apply_to_open_prs` and `default_responsible_user_id`.
- Validation per item reuses the rules of `SaveRepositoryRequest` (extract them so both requests share one definition). Also: a repository that is already on Yak, and duplicate Sentry projects across items in the same batch, fail that item.
- Partial success: valid items are created (same steps as `store`: create, `ensureKnown`, dispatch setup, queue Sentry work, apply review to open PRs); invalid items are not. The response redirects to the progress page with the created ids; when some failed, the failed items and their errors go back so the pick page shows them in their rows (keep the selection). Decide the exact mechanism in the plan (e.g. redirect back with errors keyed `repositories.N.field` when any item fails, and flash the created ids so the pick page shows a "3 added, view setup" banner) and test it.
- The single-repo `store` stays for existing callers if any; the page uses bulk only.

### Setup concurrency

- At most 2 setup jobs run at once, so a batch of 20 never takes all 4 `yak-claude` workers. New job middleware on `SetupYakJob` (before `ClaimsTaskAtomically`): when 2 repositories already have `setup_status = running`, release the job with a short delay. Releases must not use up the job's tries (check `retryUntil()` and how `PausesDuringDrain` does it). Mark the check-then-run race with a `ponytail:` comment.

### Progress page (`Repositories/Adding`, route `repos.adding`, query `ids[]`)

- Title "N repositories added". One row per repository: name, a one-line detail (setup step or result, PR review state), a state with dot and label: Ready, Setting up, Waiting (with position in line), Failed (with the setup failure reason and a "Re-run setup" action that already exists). Link: Open repository / Watch the setup (the setup task's thread).
- Summary line "1 ready · 2 running · 2 waiting" with a small bar. Live via `usePoll`.
- Buttons: Add more repositories, Go to repositories.

## Builder's calls

- Exact copy beyond the mockup, file split of new React components, how the deferred prop loads (skeleton rows).
- Use console-ui components (Checkbox, Toggle, TextInput, Select, Textarea, Button, StatusPill) and app tokens; no left-border accent stripes.
