# Add repositories Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the one-at-a-time add page with a bulk picker plus a setup progress page.

**Architecture:** A shared `InstallationRepositories` service feeds the search endpoint and a deferred `repositories` prop. `POST repos/bulk` validates each item on its own (shared `RepositoryRules`), creates the valid ones, and either redirects to `repos.adding` or goes back with errors keyed `repositories.N.field` plus a flashed `added` list. A job middleware caps running setups at 2. Client rules live in `resources/js/lib/addRepositories.ts`.

**Tech Stack:** Laravel 13, Inertia 3 deferred props, React 19, console-ui, Pest 4, node --test, Playwright page tests.

**Spec:** docs/superpowers/specs/2026-12-15-add-repositories-design.md

## Global Constraints

- Builds on PR #490 (reuses `sentryProjectGuess.ts`, `unclaimedErrors.ts`); merge after it.
- Icons from lucide-react only; no coloured left-border stripes; neutral example names in tests.
- At most 2 setup jobs run at once; releases must not consume tries (`retryUntil` governs).
- Active filter: not archived and pushed within 365 days. New selections default to PR review on.

## Review Focus

- Duplicate Sentry project inside one batch: second item fails, first is created.
- Repository already on Yak (slug or github_full_name): item fails, others succeed.
- GitHub unreachable: error shown instead of list, with health link.
- Open-PR review call fails for one repository: repository still created, batch not aborted.
- Empty batch: validation error, nothing created.

## Tasks

### Task 1: Shared GitHub listing and rules
Files: `app/Services/Repositories/InstallationRepositories.php` (new), `GitHubRepoSearchController`, `AppService::listInstallationRepositories` (adds `archived`), `app/Http/Requests/Repositories/RepositoryRules.php` (new, used by `SaveRepositoryRequest`).
- [ ] `InstallationRepositories::fetch(): array{0: list, 1: ?string}` and `addable(): array{repositories, error, onYakCount}`; search controller uses it. Existing search tests stay green.

### Task 2: Bulk store
Files: `BulkStoreRepositoriesRequest`, `RepositoryController::bulkStore`, route `repos.bulk-store`, `repos.adding`; `tests/Feature/Repositories/BulkStoreRepositoriesTest.php`.
- [ ] Tests: partial success, duplicate Sentry in batch, already on Yak, review applied to open PRs only when on and `apply_to_open_prs`, empty batch.
- [ ] Implement; failures go back with `repositories.N.field` errors and flash `added`.

### Task 3: Pick and progress pages' props
Files: `RepositoryController::create` (deferred `repositories`, `onYakCount`, `error`, `added`, `installationUrl`), `RepositorySetupProgress` data class, `adding` action; `assertInertia` tests.

### Task 4: Setup concurrency
Files: `app/Jobs/Middleware/LimitsConcurrentSetups.php`, `SetupYakJob::middleware`; middleware test (2 running releases, 1 running passes, own repo excluded).

### Task 5: Client rules
Files: `resources/js/lib/addRepositories.ts` + `.test.mjs`: `filterRepositories`, `filterCounts`, `toggleSelection`, `toggleAll`, `selectionSummary`, `progressSummary`.

### Task 6: Pages
Files: `pages/Repositories/Create.tsx`, `components/repositories/add/*`, `pages/Repositories/Adding.tsx`, types; delete `GitHubRepoPicker.tsx`.

### Task 7: Page test and fixtures
Files: `tests/Pages/repositories/add.test.ts`, `tests/Feature/Pages/RepositoryPagesTest.php` (create, adding fixtures).

### Task 8: Screenshots and PR
