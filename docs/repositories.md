# Repositories

A repository is a codebase Yak can work in. This page covers how to add one, what setup does, how an incoming task is routed to a repository, and what each section of a repository's settings does. Settings that can also live in the repository itself are in [Repository config](repo-config.md).

## Who Can See A Repository

Yak follows GitHub. You see a repository in Yak when you can open it on GitHub, and nobody gets an exception, Yak admins included. A repository that you cannot open is not in any list, search, picker or count, and a link to it answers "not found". The same goes for its threads, reviews, previews, runs and files, on the web, in the apps and over SSH.

| Your access on GitHub | What you can do in Yak |
|---|---|
| None, or no connected GitHub account | Nothing. Yak does not say that the repository exists. |
| Read | Start threads, ask questions and ask for changes. A risky change waits for a second person before its pull request opens. See [The co-owner gate](repo-config.md#the-co-owner-gate). |
| Write | The same, and pull requests open without a second person. |
| Admin | The same, and you change how Yak works with the repository. |

- **Connect GitHub first.** Yak asks for it on your first visit. Until then you see no repositories, and you can only start threads without one.
- **Public repositories** are open to everyone who connected a GitHub account.
- **A thread with several repositories** shows only to people who can open all of them, its sub-threads included. Sharing a thread does not give access to its repositories.
- **Changes on GitHub arrive within ten minutes.** Yak reads who can open each repository every ten minutes. For an internal repository it asks about the members of the enterprise once an hour. **Check again** on the card that says you have no repositories asks at once.
- **When GitHub does not answer**, the last answer stays valid for 24 hours, and the repository list says how old it is. After that Yak shows nothing until GitHub answers again.
- **A repository that was removed from Yak** leaves its threads to their owners.
- **A repository that is gone from GitHub**, or that the GitHub App can no longer reach, closes for everyone after 24 hours. Somebody with access to the server removes it with `yak:remove-repository <slug>`, which switches it off when it has tasks.
- **Automations** work with the access of the person who made them. "All repositories" means every repository that person can open.
- **Setup, reviews and previews of a private repository** run with a token that reads every private repository the GitHub App is installed on, so that an install can fetch private packages and submodules. It cannot push. Code in one of these sandboxes can therefore read a repository that the person who started it cannot open. Leave a repository out of the GitHub App's installation when that is not acceptable.
- **Slack, Linear, email and pull request comments**: Yak checks the person who asks. Everyone in a Slack channel can read what Yak answers there, so ask about a private repository in a private channel or in Yak.

## Adding A Repository

You can add a repository that you administer on GitHub. A Yak admin can add every repository that they can open there.

1. Open **Repositories** and choose **Add repository** (`/repos/create`).
2. The page lists your repositories that the GitHub App can reach and that are not on Yak yet. If one is missing, **Give the Yak app access to more** opens the App's settings on GitHub. **Active** (the default) leaves out archived repositories and those not pushed to in a year; **All** shows everything; **Selected** shows your picks. Search matches the name and the description.
3. Tick the repositories to add. Each one gets a **Review PRs** switch (on by default). Open a row to change its display name, default branch, description, CI system and Sentry projects; Yak detects the CI system and guesses a Sentry project when you tick a row.
4. In **For every repository you add**, choose whether Yak also reviews the pull requests that are open now, and who the responsible person is.
5. Choose **Add N repositories**. Yak creates every valid one and shows a reason in the row of any it could not add; the others are not held back. A progress page then follows each setup (see [The Setup Task](#the-setup-task)). At most two setups run at once; the rest wait their turn.

The repository must be reachable by the GitHub App installation. Yak clones over HTTPS with the App's token.

### Personal Repositories

You can add repositories of your own GitHub account too. You do not connect GitHub a second time.

1. On the add page, find your account under **GitHub accounts** and choose **Choose repositories**. GitHub opens on your account.
2. Pick the repositories Yak may use, and install the App.
3. Go back to the add page. It asks GitHub again and lists your repositories with the others. **Check again** does the same by hand.

An owner of the organization has to make the GitHub App public once, see [Personal GitHub accounts](channels.md#personal-github-accounts). Until then the card says so.

- **Only your own account counts.** Yak ignores every other account that installed the App.
- **GitHub still decides who sees the repository**, as for every other one.
- **A thread works in one GitHub account.** It cannot hold a company repository and a personal one, because the git token of a sandbox reaches one account. Start a thread for each.
- **Sandboxes reach only what is on Yak.** A sandbox of a private personal repository can read your other private repositories that are on Yak too, and none that you only chose on GitHub.
- **`gh` works as you.** During your turns, `gh` in the sandbox uses your own GitHub access, which reaches every repository that both you and the App can open. With the App on your account, that includes the personal repositories you chose, also in a company thread that teammates can read. Choose only what Yak needs.
- **To take the access back**, open **Choose repositories** again and remove the repository or the App there.

At most one repository is the default, and a Yak admin picks it. Only a Yak admin links Sentry projects, because both reach past the one repository.

The default starts work that names no repository, for people who can open it. Marking a repository as default clears the flag on the others. The slug is generated from the repository name, is unique, and never changes, even if the repository is renamed on GitHub.

## The Repository Page

Open a repository from the **Repositories** list. The list shows each repository's slug, name, your access on GitHub, CI system, setup status, base version, active state, default flag, task counts (total and last 7 days), whether PR review is on and its approval level.

![The repository settings page showing the General section](screenshot-repository-page.png)

A repository's settings are split into sections: **General**, **PR review**, **Auto-approval**, **Previews**, **Sandbox**, **Accounts** and **Danger zone**. A list sits at the left of the page, and a menu replaces it on a phone. The header shows the slug, whether the repository is active, whether PR review and previews are on, the approval level, and **View on GitHub**.

Administrators of the repository on GitHub change these settings, and so do Yak admins who can open it. Everyone else who can open the repository reads them.

Under the header, a strip reports on `.yak/` config. A field that a `.yak/` file sets shows the file value read-only with a badge naming the file, and a **Propose a change** link where the file can be edited on GitHub. Saving never writes a locked field. See [Repository config](repo-config.md#where-config-comes-from).

Text fields save together with the section's save bar, which appears once something changes. Switches and menus save the moment you change them and show a "Saved" message. Leaving a section with unsaved text asks first.

A public repo shows a list of what Yak can use there and what is off. The limits have no setting. See [Public repos](public-repos.md).

### General

| Field | What it does |
|---|---|
| Slug | Read-only. Yak's internal identity for the repository. |
| GitHub repository | Shown only if the repository was renamed on GitHub. Read-only. |
| Display name | Name shown in the dashboard and thread lists. |
| Git URL | HTTPS clone URL. |
| Default branch | The branch Yak bases work on and opens pull requests against. |
| Public site URL | Shown in the browser bar of walkthrough videos. Locked by `walkthrough.public_site_url`. |
| Sentry projects | Maps Sentry issues from these projects to this repository. A repository can link several projects, and a project belongs to one repository. A picker when the Sentry integration can list projects, otherwise **Sentry project slugs** (one per line). Linking a project makes Yak create its Sentry alert and sweep its backlog, and each project shows the alert's status with a **Try again** button after a failure. |
| Sentry policy | Overrides the defaults from the Automations page for this repository: minimum level, event count, window, daily limit and whether the backlog is included. A field left empty follows the default. See [Channels > Sentry](channels.md#sentry-optional). |
| Description | One line on what the repository does. Yak uses it to route natural-language tasks. Locked by `description` in `.yak/config.yml`. |
| Agent instructions | Notes added to Claude's instructions for this repository. Locked by `.yak/AGENTS.md`. |
| Default repository | Tasks that name no repository can land here. Saves at once. |
| Default responsible | The person who owns tasks that nobody started, such as Sentry alerts and CI scans. Saves at once. |
| CI system | None, GitHub Actions or Drone. Where Yak reads CI results after it pushes a branch. Locked by `ci`. Saves at once. |

A **Getting started** checklist shows above the fields until the sandbox, the config file, PR review, the protected assets file and two weeks of shadow approvals are all done.

### PR review

| Field | What it does |
|---|---|
| Review pull requests | Yak reviews every open, non-draft pull request. Locked by `review.enabled`. Turning it on asks whether to review the open PRs too. See [PR review](pr-review.md). |
| Review open PRs | Button that queues a review for each open, non-draft pull request. |
| PR review path filters | Globs Yak leaves out of reviews. Locked by `review.exclude_paths`. |
| Co-owner gate | Status only: whether the gate is on, and whether owners can be asked. The mode is set in `.yak/config.yml`. See [Repository config](repo-config.md#the-co-owner-gate). |
| Concerns | The kinds of change a human must look at, kept in `.yak/risk-profile.yml` and managed on the Approvals page. Draft them with Yak, which opens a PR. See [Repository config](repo-config.md#risk-profileyml). |

### Auto-approval

The approval level and whether Yak is armed. See [PR review](pr-review.md#risk-based-approval-opt-in).

### Previews

| Field | What it does |
|---|---|
| Branch deployments | Serve a preview for every open PR branch. See [Previews](previews.md#branch-deployments). Saves at once. |
| Investigate failed previews | Appears when branch deployments are on. When a preview fails, Yak looks into it, opens a repair pull request if the shared preview setup is broken, and tells the PR author. See [Previews](previews.md#preview-repair). Saves at once. |
| Port, Health probe path, Cold start command, Checkout refresh command, Wake timeout (seconds) | The preview recipe stored in Yak. A value from `.yak/preview.yml` locks its field, and a committed `.yak/preview.sh` replaces the checkout refresh command. See [Repository config](repo-config.md#previewyml). |
| Rebuild all previews | Rebuilds every running preview for the repository. |

### Sandbox

| Field | What it does |
|---|---|
| Template | The snapshot new sandboxes start from and the yak-base version. A warning badge shows when a newer base version is available. **Run setup again** rebuilds it. |
| Activity | Task and review counts for the repository. |
| Setup history | The repository's setup tasks, with status, start time and duration. |

### Accounts

| Field | What it does |
|---|---|
| Account, Model | Your own Claude account and model for this repository. See [Claude accounts](claude-accounts.md). |
| Yak account | The Yak account that runs work nobody started. Admins change it, everyone else sees it. |

Each choice saves at once.

### Danger zone

**Deactivate** or **Activate** controls whether Yak accepts tasks for the repository. Deactivating keeps history and stops new tasks. **Delete** is only possible for a repository with no tasks.

### Open a config PR

A repository that was added before it had a `.yak/` directory shows "Settings are stored in Yak, not in the repository". Choose **Open a config PR** to open a pull request that moves today's settings into `.yak/`. A repository whose setup has not finished shows **Run setup** instead, because setup opens that PR itself. See [Repository config](repo-config.md#migrating-an-existing-repository).

### Datasets

A repository can declare a large dataset in `.yak/config.yml` that Yak downloads once and clones into its sandboxes and previews. An admin approves the logins and the size before the first download, in the **Dataset** section of the repository's settings. That section also shows the state of the dataset, and the repository list has a badge when one waits for approval. Sandboxes of public repositories get no data, and data downloaded with a login is also never given to them. Deleting the repository removes its data. See [Repository config](repo-config.md#datasets) and [Operations](operations.md#datasets).

## The Setup Task

When you add a repository, Yak dispatches a setup task: a one-shot Claude run that is not a thread. It runs on the account of the repository's **Setup** route (see [Claude accounts](claude-accounts.md#routing)).

### What It Does

1. Reads `README.md`, `CLAUDE.md`, `docker-compose.yml` and other config files.
2. Sets up the dev environment: starts services, installs dependencies, runs migrations and seeders.
3. Verifies it works by starting the dev server and running the test suite.
4. Opens a pull request that adds `.yak/config.yml` and `.yak/preview.yml`, if neither exists. Settings apply once the PR merges.

### Sandbox Template

When setup succeeds, the setup sandbox is snapshotted and becomes the repository's **sandbox template**. Every thread gets its own sandbox, started from this template in about two seconds. The template already has Docker images pulled, dependencies installed and the database migrated. Changes in one thread's sandbox never reach another. Repositories added to a thread later ([multi-repo threads](multi-repo.md)) are cloned into the sandbox and do not use a template.

Two things rebuild a template. A newer `yak-base` version (shown as a **Base** badge on the list and the sandbox section) re-provisions it on the next run. A changed `.yak/setup.sh` on the default branch discards it, and Yak runs a fresh setup before the next task starts.

### Setup Status

| Status | Meaning |
|---|---|
| `pending` | The repository was added but setup has not started. |
| `running` | The setup task is executing. |
| `ready` | Setup succeeded. The repository accepts tasks. |
| `failed` | Setup failed. Open the task under **Setup history** for the log. |

### Re-running Setup

If the dev environment breaks (new Docker services, changed migrations, new dependencies), re-run setup:

- **Dashboard:** open the repository's **Sandbox** section and choose **Run setup again**.
- **Command line:** `docker exec yak php artisan yak:setup-repo my-app`

Re-running setup builds a fresh environment and replaces the template.

## Routing Tasks To Repos

A task that arrives through a channel names no repository field, so Yak works one out. It stops at the first rule that matches. Only active repositories are considered.

1. **Explicit mention**: `@yak in my-cli: ...`, `--repo=my-cli`, or `repo: my-cli` in a Linear issue. The name in Yak, the name on GitHub and an earlier name all work. When you cannot open the repository or Yak does not have it, Yak says that it cannot find it, or asks which repository you mean.
2. **Several repositories named**: if the text names more than one active repository slug, Slack and email create one task per repository, and each task runs in its own thread.
3. **Sentry project**: one of the linked Sentry projects of a repository matches the issue's project.
4. **One active repository**: it is the answer.
5. **The router**: when an Anthropic API key is configured on the host, a small Haiku model reads the task text and the repositories' descriptions. It picks a repository only at 70% confidence or higher.
6. **Ask**: Slack, Linear and email tasks that are still unclear wait in `awaiting_clarification` and ask in the Slack thread, the Linear session or the Yak thread. This avoids running Claude in the wrong codebase.
7. **Default repository**: other channels use the repository marked as default.

A good **Description** on each repository makes rule 5 work. `yak:sync-repo-descriptions` fills missing descriptions from GitHub (`--force` overwrites existing ones).

### Multi-Repo Requests

Routing picks the repository a task starts in. A thread can also work across several repositories, with Claude adding repositories as it goes and one pull request per changed repository. See [Multi-repo threads](multi-repo.md).

## CLAUDE.md: The Highest-Leverage Config Point

Every repo should have a `CLAUDE.md` at its root. Claude Code loads this file in every thread and it is the single most important customization point. That is how you teach Yak the conventions, patterns, and landmines specific to your codebase.

**A good `CLAUDE.md` reduces rework and bad PRs more than any other change you can make.**

### What To Put In It

- **Project structure**: where controllers, models, tests live; which directories are off-limits
- **Code conventions**: naming, type hints, docblock style, preferred patterns
- **Test patterns**: test framework, factory usage, how to run a single test, what tests to run for a given file
- **Do-not-touch list**: vendored files, generated code, migration files from past releases, packages you don't own
- **Known quirks**: environment setup steps, hidden dependencies, services that must be running
- **Dev environment**: how to start the dev server, default ports, how to seed test data, how to log in with a test user for visual capture

### Example Structure

```markdown
# CLAUDE.md

## Project Structure
- app/Http/Controllers/: HTTP controllers; one invokable per action
- app/Services/: external API clients and business services
- app/Models/: Eloquent models; use factories in tests
- tests/Feature/: feature tests (RefreshDatabase enabled globally)

## Conventions
- Use single quotes unless interpolation is needed
- Explicit return types on all methods
- Pest for tests: no PHPUnit class syntax

## Testing
- `vendor/bin/pest --compact --filter={name}` for a single test
- For controller changes, run `tests/Feature/Http/` only
- Full suite runs on CI, not locally

## Do Not Touch
- app/Legacy/: scheduled for deletion in Q2
- database/migrations/2019_*: frozen, don't amend
- lib/vendor-patches/: maintained by hand

## Dev Environment
- `docker-compose up -d` brings up mysql, redis, meilisearch
- App runs at http://localhost:8000 after `php artisan serve`
- Test user: test@example.com / password (seeded via DatabaseSeeder)
```

### Iterating On CLAUDE.md

Treat `CLAUDE.md` as a living document. Every bad Yak PR is a signal that `CLAUDE.md` needs a new rule. When a reviewer rejects a PR for a convention Yak should have known, add that convention to `CLAUDE.md`: the next task won't repeat the mistake.

## Repo Management Pages

- `/repos`: the list.
- `/repos/create`: the add form.
- `/repos/{slug}/edit`: the General section of the repository page described above. The other sections are at `/repos/{slug}/settings/review`, `/previews`, `/sandbox`, `/accounts` and `/danger`, and Auto-approval is at `/repos/{slug}/approvals`.

## PR Review Toggle

The **Review pull requests** switch in the **PR review** section turns on reviews for the repository. Path filters narrow what Yak reviews. See [PR review](pr-review.md) for the flow, the filters and risk-based approval.

## Repo Refresh

No scheduled command fetches repositories. Freshness comes from three places:

- Each thread's sandbox starts from the repository's template, and a restored sandbox fetches the thread's branch from GitHub.
- Yak re-reads `.yak/` after every push to the default branch.
- Templates rebuild when `yak-base` changes or `.yak/setup.sh` changes (see [Sandbox Template](#sandbox-template)). To rebuild one yourself, re-run setup.

## What Isn't Stored Per-Repo

Yak stores only the settings in the repository's settings sections. Everything else is read from the repository when needed:

| Thing | Where it comes from |
|---|---|
| Language and framework | `README.md`, `CLAUDE.md` and file inspection by Claude |
| Test commands | `CLAUDE.md` and `composer.json` or `package.json` scripts |
| Dev server command | `CLAUDE.md` and `docker-compose.yml` |
| Dependency install commands | `CLAUDE.md` and detected package managers |
| Test credentials for visual capture | `CLAUDE.md`, seeder files or `.env.example` |

`CLAUDE.md` is the one file you maintain. Because it lives in the repository, it travels with the code.
