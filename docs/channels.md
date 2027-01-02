# Channels

A channel connects Yak to another tool: GitHub, Slack, Linear, Sentry, email or Drone. A request from a channel becomes a task, and the task runs as a turn in a thread (see [Concepts](concepts.md)). To see where your channels stand, open **Settings > Channels**.

A channel fills one or more of these roles:

| Role | What it does | Example |
|---|---|---|
| **Input** | Creates tasks from outside events | `@yak` mention in Slack, Linear issue assigned to Yak, Sentry alert, `/yak` on a GitHub issue |
| **CI** | Tells Yak how a build ended | GitHub Actions, Drone |
| **Notification** | Posts status updates and results | Slack thread reply, Linear agent session, GitHub comment |

A channel is on when its credentials are set. Yak registers webhook routes only for channels that are on. The webhook address of any other channel returns 404.

**Yak responds where you asked.** A task from Slack gets its results in the Slack thread, a task from Linear in the agent session, and a task from a GitHub issue on the issue. These cases differ:

- **Email** gets one acknowledgment. Everything after that is in the thread and in the sender's Slack direct messages.
- **Sentry** and **`yak:run`** have no conversation to answer in. Their results are in the thread and the pull request.
- **Linked Linear tickets** also get the updates of their thread, whatever channel the work came from.
- **Private threads** post no status or results to Slack, Linear or a GitHub issue. Direct messages go only to people who can open the thread.

> **Scope.** Channels cover tasks. PR checks and branch previews work with GitHub directly.

## Who can start work

Yak checks the person who asks, and works only in repositories that this person can open on GitHub (see [Who can see a repository](repositories.md#who-can-see-a-repository)).

| Channel | Who | What anyone else gets |
|---|---|---|
| Slack, Linear | A Yak user with a connected GitHub account | A reply that says what is missing |
| Email | The same, writing from a sign-in or confirmed address | Nothing for an unknown address. A Yak user who cannot use the repository gets an email that says why |
| GitHub | A person whose GitHub account is linked to a Yak user who can open the repository, or a person with write access to it | Nothing |

Yak matches people in Slack and Linear by their email address. In Slack, guests and people from other organizations are ignored.

## Which Claude account a channel uses

A thread runs on one Claude account. For a task from a channel, it depends on who started it:

- **A Yak user**, through Slack, Linear, email or a GitHub issue: the account that person set for the repository, then their default account, then a shared account.
- **Nobody Yak can match**: a shared account. This covers a GitHub issue from someone without a Yak user, a `/yak` comment that starts work on a pull request Yak did not open, and `yak:run`.
- **Yak itself**, for Sentry issues, CI failures, flaky tests and broken previews: the account of the repository's **Observations** route (see [Routing](claude-accounts.md#routing)).

A follow-up in the same conversation stays on the thread's account. [Claude accounts](claude-accounts.md#which-account-a-thread-uses) has the full order and says which shared account Yak picks.

## What a reply does while Yak is working

A reply from a channel never interrupts the running turn. It waits, and then runs as its own turn under the name of the person who wrote it, oldest first.

| Channel | A reply while Yak is working |
|---|---|
| Slack | A mention, or a reply meant for Yak, waits. Before the PR exists, Yak reacts 👀 to it. Other replies are kept as comments (see [Which replies are for Yak](#which-replies-are-for-yak)). |
| Linear | A reply in the agent session waits. Yak confirms it in the session. |
| GitHub | A `/yak` comment on an issue or a pull request waits, and Yak reacts 👀 to it. Comments on a pull request that Yak opened are first collected for 60 seconds and run together. On a pull request that Yak did not open, Yak also replies that the request is queued. On a pull request, a request that only needs an answer does not wait. |
| Email | A reply in an email thread that already started a task is ignored. |

Waiting messages show in the thread. Someone who can drive the thread can click one there to send it into the running turn, except a GitHub review. After a stop or a failed turn, waiting messages stay where they are (see [Asking Claude: steer and queue](threads.md#asking-claude-steer-and-queue)).

When Yak waits for an answer to a question, a reply can be that answer (see [Clarification Flow](#clarification-flow)).

## Actions

Ask Yak to do something in one of your tools instead of changing code, and it does it and replies with links. There is no PR and no report. Yak can use your [connections](connections.md) and the `gh` CLI.

Examples:

```
@yak is there an issue for slow CSV exports? If not, file one in the Platform team
@yak turn this thread into an issue and assign it to whoever reported the bug
@yak split PLAT-412 into sub-issues, one per endpoint
@yak resolve the Sentry errors fixed by #1234
@yak which errors started after yesterday's release? File issues for the top three
@yak comment on every open PR older than two weeks and ask if it is still needed
@yak add the needs-review label to the open PRs that touch billing
@yak find every call to the old export endpoint and file one issue per owning team
```

- **Where it works.** Slack mentions and DMs, email, `/yak` on a GitHub issue, dashboard threads, and `yak:run --research`. You do not need the `research:` prefix: Yak sees that the request is an action. An issue assigned to Yak in Linear becomes an action too when its text reads like one, but Slack or a thread is a better place to ask.
- **Duplicates.** Before Yak creates an issue or similar item, it searches for one that already exists, and links or updates that instead.
- **Skills.** Yak uses an installed skill that covers the tool, such as your team's guide for writing issues.
- **Asking first.** If a request touches more than 3 items, is destructive (close, delete, resolve, archive), or posts where people other than you will see it, Yak lists every planned change and makes none of them without your OK. You answer in the same thread, as with any [clarification](#clarification-flow). A small single change you clearly asked for goes ahead. This rule holds in every run, not only in actions. It lives in Yak's prompt, so treat it as a strong default, not a hard block.
- **Adding a tool.** An admin adds its MCP server under **Settings > Connections**. A tool that changes something in the other system stays off until an admin turns it on. For example, a Slack connection lets Yak post to other channels. Linear is listed there by itself while it is connected.
- **GitHub.** When you ask in Yak or Slack, `gh` acts as you, with the GitHub account you linked, so GitHub's own permissions apply. If you linked none, `gh` only reads. Requests from GitHub, Linear, email and `yak:run` use the Yak GitHub App, which can write issues and pull requests but cannot push or merge. See [GitHub account](concepts.md#github-account).
- **Public repos.** A thread in a public repo reaches only that repo with `gh`, and its connections can be off. See [Public repos](public-repos.md#what-is-off).
- **What an action never does.** Push code, or submit, approve or dismiss a pull request review. Yak merges a pull request only when you ask for that merge (see [Merge a pull request](threads.md#merge-a-pull-request)).

## Channel Summary

| Channel | Roles | Required | Where usage begins |
|---|---|---|---|
| GitHub | CI (Actions), input (issues, PR comments), notification (issues, PRs) | **yes** | `/yak` on an issue or a pull request |
| `yak:run` command | Input | **yes** | Run it on the server, no setup |
| Slack | Input, notification | no | Mention `@yak` or send it a direct message |
| Linear | Input, notification | no | Assign an issue to Yak |
| Sentry | Input | no | Link a Sentry project to a repository |
| Email | Input | no | Forward an email to Yak |
| Drone CI | CI | no | Set `ci_system: drone` for the repository |

The smallest setup is **GitHub + the `yak:run` command**. Everything else is optional.

---

## GitHub (required)

GitHub is the only channel Yak cannot run without -- it needs it to push branches and open PRs.

**Roles:** CI (via Actions), notification (PR bodies, PR and issue comments), input (`/yak` on issues, follow-up commands on open PRs).

### Setup

The Ansible provisioner creates a GitHub App automatically. You provide `github_org` in vault; Ansible handles app creation, installation, and credential storage.

If you already have a GitHub App and want to reuse it, fill in `github_app_id`, `github_app_private_key`, and `github_webhook_secret` in `ansible/vault/secrets.yml` before running the playbook.

### Permissions

| Permission | Access |
|---|---|
| Contents | Read & Write (push branches) |
| Pull requests | Read & Write (create PRs, add labels) |
| Issues | Read & Write (react to follow-up comments) |
| Checks | Read & Write (CI results, the `yak / config` check) |
| Actions | Read & Write (flaky-test scan and CI failures read job logs; a failed run gets one re-run of its failed jobs) |
| Metadata | Read (default) |

### User sign-in with GitHub

This is required. Yak shows people only the repositories that they can open on GitHub (see [Repositories](repositories.md#who-can-see-a-repository)), so it needs to know which GitHub account belongs to which Yak user. People connect their account on their first visit, or later in **Settings > Profile**, through the GitHub App's user authorization. Yak stores the GitHub id, the login and an encrypted token, which it uses to open pull requests under that person's name and to list the repositories they can add.

Setup:

1. In the GitHub App settings, set the **Callback URL** to `https://<your-yak-domain>/settings/github/callback`. Apps created from Yak's manifest get this automatically. Leave "Request user authorization (OAuth) during installation" off.
2. Under **Client secrets**, click **Generate a new client secret**. Copy it right away, GitHub shows it once.
3. Copy the **Client ID** from the top of the same page.
4. Set both values and re-run the playbook. In `ansible/vault/secrets.yml`:

```yaml
github_app_client_id: "Iv1.abc123"
github_app_client_secret: "..."
```

The playbook writes them to the container environment as `YAK_GITHUB_APP_CLIENT_ID` and `YAK_GITHUB_APP_CLIENT_SECRET`. Outside Ansible, set those two variables directly (see `.env.example`).

Without them nobody can connect an account, so nobody sees a repository. Yak then says that an admin has to finish the setup.

### Personal GitHub accounts

People can add repositories of their own GitHub account (see [Personal Repositories](repositories.md#personal-repositories)). GitHub lets a private App be installed only on the account that owns it, so an owner of the organization makes the App public first: in the App settings, under **Advanced**, **Danger zone**, choose **Make public**.

- Anyone on GitHub can then install the App. Yak drops every event of an account that has no repository on Yak, and lists no repository of an account whose owner does not use Yak.
- GitHub does not let you make the App private again while another account has it installed.

`YAK_GITHUB_INSTALLATION_ID` stays the installation of the organization.

### Webhook Events

The GitHub App subscribes to:

- `check_suite.completed`: CI result processing
- `check_suite.rerequested` and `check_run.rerequested`: "Re-run all checks", or "Re-run" on the `yak / config` check, runs that check again on the same commit. GitHub sends `check_run.rerequested` to the app that owns the check without a subscription
- `check_run.completed` and `status`: refresh the pull request's mergeability, and stamp the thread's last pull request event. Needs the `statuses: read` permission, which existing installations accept when the App updates
- `workflow_job.completed` (**Workflow jobs**): spots GitHub Actions jobs that fail on several branches for a shared cause, so Yak can open one PR to fix it
- `pull_request.closed`: merge/close tracking (also denormalizes onto `pr_reviews`)
- `pull_request.opened` / `ready_for_review` / `reopened`: triggers a full PR check when `pr_review_enabled` is on
- `pull_request.synchronize`: refreshes the branch preview and re-runs the `yak / config` check. It does not trigger a check by Yak
- `pull_request.review_requested`: re-requesting review from the Yak bot triggers an incremental PR check. So does a `/yak check` comment
- `issue_comment.created`: `/yak` comments on an issue or an open PR (see [Issues](#issues) and [Follow-ups](#follow-ups) below)
- `issue_comment.created` / `edited` / `deleted` on a pull request of a thread: what people say there shows in the thread's **Feedback** tab (see [The review in a thread](pr-review.md#the-review-in-a-thread))
- `pull_request_review.submitted`: review feedback on Yak's PRs, and `/yak` summons in reviews and inline comments on any PR (see [Follow-ups](#follow-ups) below)
- `pull_request_review_comment.created`: `/yak` follow-up replies on an inline review comment (the file, line, and diff hunk are passed to Yak as context)
- `pull_request_review_thread.resolved` / `unresolved`: keeps the count of open review threads on a pull request current. Existing installs must enable **Pull request review thread** in the GitHub App's event subscriptions, or resolving a thread on GitHub does not update Yak. Pull requests that were already open get their teammates' reviews synced automatically: the deploy's migrations run `php artisan yak:sync-teammate-reviews` once. Run it again by hand to resync
- `push`: refreshes branch preview deployments and re-reads `.yak/` when the default branch moves
- `delete`: tears down branch preview deployments
- `repository.renamed` / `repository.transferred`: keeps Yak's record of where the repo lives on GitHub current
- `issues` (**Issues**) and `release` (**Releases**): wake automations that listen for a new or labelled issue, or a published release. **Issues** also lets a new issue that starts with `/yak` start work. Existing installs must add both to the GitHub App's event subscriptions; in a public repository only issues and pull requests by owners, members and collaborators count

Webhook URL: `https://{your-domain}/webhooks/ci/github` for CI; `https://{your-domain}/webhooks/github` for PR check and follow-up events.

> **Subscribing an existing app.** Freshly provisioned apps include these events and permissions via the Ansible manifest. If you reuse a pre-existing GitHub App, add **Workflow jobs** (or shared CI failures go unnoticed), **Issue comments**, **Pull request reviews**, **Pull request review comments**, and **Pull request review threads** to its event subscriptions (or follow-ups won't fire) and bump **Issues** to **Read & Write** (or the 👀 acknowledgement on PR conversation comments will 403). Grant **Workflows: Read & Write** too, or GitHub rejects any push whose commits change a file under `.github/workflows/`. GitHub will prompt installations to re-accept the new permission.

### Accepting new permissions

Checks (Read & Write) and Members (Read) are new. Every installation has to accept them once, from the GitHub App's installation page in your organization settings. Until an installation does, Yak skips the `yak / config` check on that installation and logs a warning. Everything else keeps working. Apps that reuse a pre-existing GitHub App also need the **Push**, **Delete** and **Repository** events subscribed. See [Repository config](repo-config.md) for the check itself.

### Repository renames

A repository's `slug` is Yak's internal identity: it is the foreign key for tasks, the base of preview hostnames, the sandbox template alias, and the on-disk clone path. It never changes.

Where the repository lives on GitHub is tracked separately, in `github_repo_id` (immutable) and `github_full_name` (`owner/name`). Inbound webhooks resolve by repo id first, then by GitHub name, then by slug. A `repository.renamed` or `repository.transferred` event updates the GitHub side in place, so nothing else has to move.

If a rename happened while the app was not subscribed to the `repository` event, heal the record after the fact:

```
php artisan yak:sync-github-repo-identity --dry-run   # preview
php artisan yak:sync-github-repo-identity
```

GitHub redirects requests for a repository's old path, so the stale name Yak holds is enough to rediscover the current one.

### Usage

If your repos use GitHub Actions for CI, set `ci_system: github_actions` in the repo definition. Nothing else is required -- the GitHub App receives check suite events automatically.

When a workflow run fails, Yak first re-runs its failed jobs once on the same commit, so a flaky test does not cost an agent retry. Only a job that fails twice counts as a CI failure. The exception is a branch that is behind a default branch which has passed the failing CI: Yak updates that branch before any re-run, and the updated commit gets the one re-run if it fails. The retry prompt then includes the lines of each failed job's log leading up to the error. When CI stays red on a branch that is behind, the CI card of the thread shows how many commits are missing and a **Sync with main** button, with the name of your base branch. It merges the base branch into the branch with a merge commit, and CI runs again. If that conflicts, nothing changes and the card offers to let Yak resolve the conflicts.

**Important:** the GitHub App must NOT be in your branch protection bypass list. Risk-based approval is an explicit per-repository opt-in; Yak still has no merge authority.

### Issues

Start a comment on an issue with `/yak`, or start the text of a new issue with it, and Yak works on it:

```
/yak please fix this
/yak why does this happen?
```

Yak reacts 👀 to show that it saw the request. It reads the issue and its comments, but does only what the request asks. Then it answers on the issue:

- **A question from Yak.** Comment `/yak 1` to pick an option, or `/yak` and your own answer.
- **A code change.** Yak posts what changed and the pull request. The pull request says `Fixes #12`, so merging it closes the issue.
- **An answer.** When the request is a question, Yak posts the whole answer and changes no code.
- **A stop.** Yak says why it stopped. Comment `/yak` with what it needs and it tries again.

Rules:

- **Every comment for Yak starts with `/yak`**, also an answer to a question. People can discuss the issue without starting work. Editing a text later starts nothing.
- **Who can ask.** People whose GitHub account is linked to a Yak user, and people with write access to the repository. Bots cannot.
- **One conversation.** A later `/yak` comment continues the same thread: it follows up on the open pull request or on the answer. After the pull request is merged or closed, it starts new work.
- **One repository.** Yak works in the repository of the issue and never asks on the issue to work in another one. If somebody moves the work to another repository in Yak, a private issue still gets the answers; a public one does not.
- **Asked elsewhere, answered elsewhere.** A message in the dashboard or a comment on the pull request gets its answer there. Yak posts no progress on the issue.
- **Public repositories.** Yak posts the same answers, without links to your Yak. See [Public repos](public-repos.md).
- **Automations.** An automation that listens for new issues does not start on an issue that asks Yak itself.

An existing GitHub App must be subscribed to **Issues** for the text of a new issue to work. Comments work with the **Issue comments** event that follow-ups already use.

### Follow-ups

Once Yak has opened a PR, you can keep refining it without a local checkout. Comment on the PR (or reply to an inline review comment) with a `/yak` prefix:

```
/yak also handle the empty-file case
/yak the error message should mention the row number
```

Yak reacts 👀 on the comment to acknowledge receipt, runs a follow-up turn in the same thread, applies the feedback and pushes follow-up commits to the **same branch**. It then posts a result comment when the push lands. CI re-runs and the existing auto-retry applies. The follow-up shows as a chained task under the original on the dashboard.

- **Who may trigger Yak.** A person on GitHub starts or steers Yak (a prefixed comment, a review, `/yak check`, resolving a review thread) only when their GitHub account is linked to a Yak user (**Settings**) who can open that repository on GitHub, or they have write access to the repository. Everyone else is ignored without a reply, and bots never count. Linking is by GitHub account id, so a renamed or reused login does not match.
- **Who may change the PR.** A `/yak` comment or review answers by default and changes code only for the PR's author and the owner of the thread that owns the PR (their GitHub login is matched case-insensitively). For anyone else who may trigger Yak, a small classifier reads the text: only a clear, explicit request such as "rename the field to `email`" makes changes. Questions, requests for an explanation and anything unclear, or a classifier failure, get an answer-only run that never pushes and is not queued behind a code run. On a pull request Yak opened, a review that requests changes always counts as a change request.
- **Private threads.** When the thread that owns the PR is private and the commenter cannot see it, the comment never reaches that thread. Yak answers in a separate guest thread for the PR instead, which later comments from anyone reuse. On a guest thread only the PR's author may have the PR changed.
- **Trigger prefixes** are configurable via `YAK_FOLLOWUP_GITHUB_PREFIXES` (default `/yak,@yak-bot[bot],yak:`, case-insensitive). A comment without a prefix is ignored.
- **Bursts are debounced.** Multiple comments within `YAK_FOLLOWUP_GITHUB_BATCH_WINDOW_SECONDS` (default `60`) are collapsed into a single follow-up run, so a flurry of review notes produces one coherent revision rather than racing pushes.
- **Inline review comments** carry their file, line, and surrounding diff hunk into the instruction, so "this variable name is confusing" lands with the context Yak needs.
- **Merged or closed PRs** decline politely and point you at a fresh issue or task -- follow-ups only work while the PR is open.

#### On PRs Yak did not open

The same prefix works on a pull request a person opened, in a registered and active repository. A reply under one of Yak's review findings is the common case:

```
/yak fix this please
```

Yak reacts 👀 and replies in the same thread with a link to the task. It then commits on top of the PR's own branch. For a reply in a thread, Yak also gets the comment you replied to, so a short request like "fix this" reaches it together with the finding it refers to.

These runs differ from follow-ups on Yak's own PRs:

- **Only a prefixed comment triggers work.** Yak checks many PRs that people opened; a plain review or comment without the prefix does nothing.
- **Yak never rewrites your branch.** It adds new commits only. If you pushed while it worked, it rebases its commits onto yours and does a plain push. It never force-pushes, and it never edits the PR description.
- **Yak replies and stops.** When the push lands it replies with a summary and a link to the commit. It does not wait for CI or retry on a CI failure. From there the branch is yours.
- **Yak answers people it may act for.** If it cannot act, it replies with the reason: the PR comes from a fork, the PR is closed, the repository is not set up in Yak, or the branch name has characters Yak will not use in a shell. A second request while a run is in progress is queued, and Yak says so.
- **Review triage must be on.** Inline summons arrive through the review event, so they need `YAK_FOLLOWUP_GITHUB_REVIEW_TRIAGE` (on by default).

---

## The `yak:run` command (always available)

`yak:run` is an artisan command on the Yak server. It creates a task from the command line, with no configuration. It is not the `yak` command you install on your own computer: for that, see [CLI](cli.md).

```bash
# Run a task against the default repo
docker exec yak php artisan yak:run TICKET-123 "Fix the broken CSV export"

# Run against a specific repo
docker exec yak php artisan yak:run TICKET-456 "Fix timeout on batch endpoints" --repo=api

# Research task (no code changes, produces an HTML findings page)
docker exec yak php artisan yak:run TICKET-789 "Audit deprecated field usage" --research --repo=api

# Run in the foreground so you can watch progress
docker exec yak php artisan yak:run TICKET-001 "Add README comment" --sync
```

The full signature:

```
yak:run {id} {description} [--repo=] [--context=] [--research] [--sync]
```

Results post to the PR (fix tasks) or to the task's dashboard page (research tasks). There is no originating channel to post back to.

---

## Slack (optional)

**Roles:** Input (task creation via `@yak` mention or a direct message to Yak, follow-ups via thread replies), notification (thread replies).

### Setup

1. Create a Slack app at [api.slack.com/apps](https://api.slack.com/apps)
2. Enable **Event Subscriptions** with request URL `https://{your-domain}/webhooks/slack`
3. Subscribe to bot events:
   - `app_mention`
   - `message.channels` (needed for thread replies -- clarification answers and follow-ups)
   - `message.im` (lets people DM Yak a task instead of mentioning it in a channel)
   - `app_home_opened` (powers the welcome DM the first time a user opens Yak's App Home)
4. Enable the **App Home** tab (under **App Home** in the Slack app config). The tab itself can stay default -- Yak uses the open event to DM the user, not to publish a Home view. On the same page, enable the **Messages Tab** and tick **Allow users to send Slash commands and messages from the messages tab**, so people can DM Yak.
5. Enable **Interactivity & Shortcuts** with request URL `https://{your-domain}/webhooks/slack/interactive` -- powers click-to-answer buttons on clarification messages.
6. Add bot scopes:
   - `chat:write`
   - `app_mentions:read`
   - `channels:history`
   - `im:history` (lets Yak read direct messages sent to it)
   - `reactions:write` (lets Yak apply status reactions to your @mention)
   - `users:read` (required: Yak looks up every sender to ignore guests and people outside the workspace, and shows the requester's name on the task)
   - `users:read.email` (lets Yak find a person's Slack account by their Yak email, for direct messages)
7. Install the app to your workspace
8. Add the following to `ansible/vault/secrets.yml`:

   ```yaml
   slack_bot_token: xoxb-...
   slack_signing_secret: ...
   slack_workspace_url: https://{your-workspace}.slack.com  # for dashboard → thread deep links
   slack_alert_channel: C0123ABCD  # channel ID for health check alerts
   ```

9. If you set `slack_alert_channel`, invite the bot to that channel (`/invite @yak`)
10. Re-run Ansible

### Health Check Alerts

The scheduler runs `yak:healthcheck` every 15 minutes. When a check fails, Yak posts the failure and the number of queued agent jobs to the channel in `slack_alert_channel`. It uses the same bot token, so no extra scopes or credentials are needed.

- Each failing check alerts at most once per 24 hours, even if it flaps. A check that is still failing a day later alerts again as a reminder.
- When every check passes again, Yak posts one recovery message per alert.
- A rejected or expired Claude account is reported separately, to the account's owner. See [Claude accounts](claude-accounts.md#invalid-and-expired-tokens).

### Usage

```
@yak fix the broken CSV export
@yak in api: fix the timeout on batch endpoints
@yak research: which endpoints still use the deprecated `accuracy_type` field?
@yak is there an issue for slow CSV exports? If not, file one
@yak help
```

Yak responds in the same thread with a Block Kit card: a personality line, context chips (repo, mode, task id) and action buttons (**View task**, **View PR**).

- **Reactions.** Yak reacts on your original @mention as the task progresses: 👀 when picked up, 🚧 while working, ✅ when a PR is ready, ❌ on failure. You can see status at a glance without opening the thread.
- **Direct messages.** You can also DM Yak the same text without the `@yak` prefix (`in api: fix the timeout on batch endpoints`). Yak replies in a thread on your message. Every message you write in that thread is for Yak, so you do not need to mention it.
- **Who can trigger Yak.** Only full members of the workspace Yak is installed in. Yak ignores guests and Slack Connect users from other organizations everywhere: mentions, thread replies, DMs and clarification buttons.
- **`@yak help`.** Sending `@yak`, `@yak help`, or `@yak ?` returns a capabilities card with syntax examples -- it does not create a task.
- **First-time intro.** The first time a given user gets a reply from Yak, the acknowledgment has a small *"First time seeing me?"* footer pointing to this doc. It only appears once per user.
- **App Home welcome.** The first time a user opens Yak's App Home tab in Slack, Yak DMs them a welcome card with syntax examples and links. Requires the `app_home_opened` event subscription above.
- **Direct ping on status changes.** When Yak needs an answer, still needs one a working day later, opens a PR, fails, or someone else cancels the task, it @-mentions the requester (and, on a follow-up, the person who replied) so they get a push. Progress ticks and expiry don't ping. Tasks started from Linear or the dashboard get the same events as a direct message from the Yak bot; a responsible person who did not start the task hears only when the PR is ready. Add `users:read.email` and reinstall the app for direct messages.
- **Start-of-work progress.** When the worker picks a task up, Yak posts a short in-thread message ("Starting on `{repo}` -- exploring the codebase now."). Closes the silent gap between ack and first push. Disable with `YAK_EMIT_START_PROGRESS=false` if you find it noisy.
- **Click-to-answer clarification.** When Yak asks a clarification question, each option is a Block Kit button. Clicking one is the same as replying in the thread: Yak stores the answer and continues the thread. Requires Interactivity & Shortcuts to be enabled in the Slack app config (step 5 above).

### Clarification Flow

Any task run (fix tasks from Slack, Linear, Sentry, flaky tests or the dashboard, PR follow-ups, and research) may end with structured questions. If a request is ambiguous, Claude Code reads the codebase and posts 2--3 specific options grounded in what it found:

```
I want to make sure I fix the right thing. Which did you mean?

1. Fix the XLSX parse failure on files with merged header cells
2. Fix the timeout on uploads over 50k rows
3. Fix the auto-detect picking "Street 2" over "Street"

Reply with a number and I'll get started.
```

The task pauses in `awaiting_clarification`. The person Yak asked can reply in the thread with a number, and Yak continues the same thread, with no re-reading and no re-analysis. A single question in Slack or Linear can be answered inline in the thread (Slack shows one button per option). Several questions, or any question from GitHub or the dashboard, are answered on the question card on the thread, and Yak posts a link to it. An unanswered question is closed after three working days (see the Slack gotchas).

### Which replies are for Yak

People talk to each other in a thread where Yak works, so Yak does not treat every reply as an instruction. A message is for Yak when it mentions Yak, or when it is written in a direct message. A reply that mentions nobody is for Yak only in these cases:

- The person Yak asked a question replies to it. That is the answer, with no check.
- A short check (a small model call) finds that the author talks to Yak and wants something done or answered now. When the check fails or is unsure, Yak stays silent.

Any other reply gets no answer and no reaction. Yak keeps it as a comment on the thread, so Claude reads it as background on its next turn and never acts on it. A thread with no Yak work stores nothing and costs no model call. A mention reaches Yak once, even though Slack sends it as two events.

### Stopping

Mention Yak with `stop`, `please stop` or `cancel`, or tell Yak in your own words to stop or stay out of it. Yak ends the running turn, cancels every task of the Slack thread that is still in progress, removes the messages waiting behind it, and reacts with a check mark. It posts no text. Finished work and pull requests stay as they are. A mention checks for a stop request too, and acts if the check fails.

After a stop the thread is muted for 30 days: replies that do not mention Yak are kept as comments without a check. A mention that Yak acts on lifts the mute. The mute lives in the cache, so a cache clear lifts it early.

### Follow-ups

After Yak has opened a PR, a mention or a reply meant for Yak in the same Slack thread keeps the conversation going. It is feedback: Yak runs a follow-up turn in the same thread, applies your message, pushes commits to the same branch and replies in the Slack thread when the push lands. A mention continues the work the thread already has. It starts a new task only when nothing can be continued (for example a merged PR, or only stopped tasks), when it names another repository (`in repo:`), or when it asks for a code change on a finished research report. A reply without a mention on a merged or closed PR gets a note that asks you to start a new request. A reply while the task is held for a co-owner also becomes a follow-up. A reply to a finished research task asks a follow-up question. Results and questions in a channel thread end with "Mention @Yak if I miss something".

Before the PR exists, a reply meant for Yak while it is working is queued (Yak reacts to it) and all queued replies are delivered together as one follow-up when the run succeeds.

Thread matching is the same mechanism that routes clarification answers, so it relies on the `channels:history` scope.

### Messages about held changes and previews

Two kinds of Slack messages need no setup beyond the bot token. When a change is held for a co-owner, Yak replies in the task's thread and sends direct messages to the people it asks (see [The co-owner gate](repo-config.md#the-co-owner-gate)). When a preview fails, Yak messages the affected authors and, if `YAK_SLACK_FEED_CHANNEL` holds a channel ID with the bot invited, posts repair news there (see [Previews](previews.md#preview-repair)).

### Gotchas

- **Channels history scope is required** for thread reply matching. Without it, clarification replies and follow-ups cannot be routed to the correct task.
- **`reactions:write` must be granted** for status reactions to appear. Without it, reactions silently fail; everything else still works.
- **`app_home_opened` event must be subscribed** for welcome DMs. Enable the App Home tab in the Slack app config even if you never customize it -- the event only fires when the tab is enabled.
- **Bot token rotation** requires re-running Ansible to update the container env vars.
- **Three working days to answer.** Yak sends one reminder after a working day and closes an unanswered clarification after three working days. Saturday and Sunday don't count.
- **Use a channel ID for `slack_alert_channel`**, not a name, and invite the bot first. Without it, or if Slack rejects the post, no alert is sent; the command logs a `Health check Slack notification failed` warning and retries on the next run.
- **`slack_workspace_url` is optional but recommended.** Without it, the dashboard's "Source: Slack" chip renders as plain text instead of linking back to the originating thread.

---

## Linear (optional)

**Roles:** Input (task delegation via Linear Agents), notification (agent session activities, issue state transitions).

Yak installs into a Linear workspace as an **Agent**: a first-class workspace participant that appears in the assignee picker without consuming a seat. Delegating an issue to Yak opens an **agent session** on the issue; Yak posts its thoughts, actions, and final result as typed activities inside that session.

### Setup

1. **Register the OAuth Application** at Linear → **Settings → API → Applications → New application**.
   - Name: `Yak`
   - Callback URL: `https://{your-domain}/auth/linear/callback`
   - Enable **Webhooks**, set the URL to `https://{your-domain}/webhooks/linear`, and under **App events** tick **Agent session events**. Under **Data change events**, tick **Issues** if automations should start when an issue is created or changes state, or if threads should follow their ticket at once when it moves to another [project](projects.md#projects-in-linear), and tick **Projects** to close a project of Yak at once when it is completed in Linear. Without them, Yak finds these changes within ten minutes. Under **Authorization events**, tick OAuth authorization events if you want to track installs.
   - Copy the app's webhook **signing secret**.
2. Add the following to `ansible/vault/secrets.yml`:

   ```yaml
   linear_oauth_client_id: lin_api_...
   linear_oauth_client_secret: lin_oauth_...
   # Defaults to https://{yak_domain}/auth/linear/callback if omitted.
   linear_oauth_redirect_uri: ""
   linear_webhook_secret: lin_wh_...
   ```

3. Re-run Ansible to push the credentials into the container.
4. **Authorize the app**: sign in to the Yak dashboard → **Settings → Linear → Connect Linear**. Approve the consent screen -- it requests scopes `read`, `write`, `app:assignable`, and `app:mentionable`. A workspace admin must approve the install.

Once installed, Yak appears in the Linear assignee picker for every team it belongs to. Team membership is managed inside Linear -- an admin adds or removes the Yak agent per team like any other user.

### Usage

Assign any Linear issue to **Yak**. For research-only tasks, either (a) include the word **"research"** anywhere in the issue title (e.g. `Research: audit deprecated field usage` or `[research] memory leak investigation`), or (b) add a **`research`** label to the issue. Label matching is case-insensitive. Use the label when the title naturally reads like a fix ("Replace AWS Inspector…") but the task is actually investigative -- it's lower-friction than rewriting the title.

Delegation opens an agent session on the issue. Yak immediately posts an acknowledgement activity, then emits progress updates as it works. When the run finishes:

- **Fix tasks** -- Yak posts a `response` activity linking to the pull request and moves the issue to the team's review state (see [Issue State Management](#issue-state-management)).
- **Research tasks** -- Yak posts the findings and moves the issue to "Done" when a done state is configured.
- **Wrong repository** -- when routing is unsure, or the agent finds the request belongs to another repository, Yak asks in the session which repo to work in and lists the options. Reply with a number or a repo name and Yak restarts the task there.
- **Failures** -- Yak posts an `error` activity explaining what went wrong; the issue state is left alone.

Follow-up messages inside the agent session are supported. Once a PR is open, commenting in the session is feedback: Yak runs a follow-up turn in the same thread, applies your message and pushes commits to the same branch (see [Follow-ups](#follow-ups-2) below). If the PR has already merged or closed, Yak declines politely and points you at a fresh issue.

#### Start from a ticket

The start screen of the dashboard lists your Linear tickets. On every other page, a tab on the right edge of the window pulls out the same list over the page. Select the tab again, or press Escape, to put it away. A phone has no tab: **Linear tickets** under **More** opens the list there. Tickets that a thread works on come first, then the tickets that are ready to start, in the order of your Linear states. Work that is under way without a thread, and finished work, is folded: select the line of a group to open it. **Unassigned** has the tickets in your teams that nobody has yet. Select the title of the list to switch between this cycle, the next cycle and everything that is open. A team without cycles shows all its open tickets. Yak reads up to about 1,500 tickets, and says so under the list when it could not load them all.

The same menu filters, groups and sorts the tickets, and sets what each row shows. Yak keeps these choices on your account, also which groups are folded.

Select a ticket to read it. The panel gets wider and shows the text with its images, the properties, sub-issues, related tickets, pull requests and the latest comments. The arrows go to the previous and the next ticket. A ticket that is under way or done has no **Start** button, because there is probably a pull request for it already. To work on it anyway, open the ticket and pick **Start a thread anyway** in its menu.

- **Open** goes to the thread that already works on a ticket. You only see threads that you may read.
- **Start** puts the ticket in the form. Add a note if you like, check the repository, and start. Yak suggests the repository of the last ticket you started in that Linear team. A ticket of a private Linear team starts a thread that only you can see, unless you pick **Team**. The first message holds the title, text and comments of the ticket as a quote, and its images.
- Starting assigns the ticket to you when nobody has it. It moves the ticket to in progress when **Settings → Linear** lets Yak move tickets. When somebody else has the ticket, Yak asks in the thread before it changes it.

Yak finds you in Linear by the email address you sign in with. If you use another address there, select **Pick yourself** once. The list then leaves out private teams, because Yak cannot check that choice. It also leaves them out after you change your email address on your profile, until you sign in with Google at the new address.

#### What you'll see during a run

- **Acknowledgement (sync).** Posted during the webhook response, before the 10-second SLA. Runs through Yak's personality agent with a short timeout, so the voice matches later messages -- if the LLM is slow or unreachable, it falls back to a static template but still sounds like Yak.
- **Start-of-work progress.** As soon as the worker picks the task up (often seconds later), Yak posts a `thought` activity describing what it's about to do. Closes the silent gap between pickup and first push on longer tasks. Controlled by `YAK_EMIT_START_PROGRESS` -- default on.
- **Push + CI.** Once the agent has changes, Yak pushes to a branch and posts another progress activity noting CI is running.
- **Final response.** On success, a `response` activity with the PR link; on failure, an `error` activity with the reason.
- **Multi-turn replies.** Commenting *inside* the agent session is state-aware: while Yak is `awaiting_clarification` your reply answers the question; once a PR is open it becomes a follow-up that pushes more commits; a `stop` signal cancels the in-flight task; and a merged/closed PR gets a polite decline.

#### Follow-ups

After the PR is open, post a comment in the agent session with your refinement. Yak posts a `thought` ack, runs a follow-up turn in the same thread, pushes to the **same branch** and posts a `response` when the push lands. CI re-runs through the existing auto-retry, and the follow-up appears as a chained task under the original on the dashboard. A comment before the PR exists is not queued: Yak answers that there is nothing to follow up on, so send it once the PR is open. Unassigning the issue from Yak cancels any in-flight work.

### Repo Detection

Linear issues use the routing rules in [Repositories](repositories.md#routing-tasks-to-repos): an explicit mention in the issue body (`in my-cli:` or `repo: my-api`), then the single active repository, then the description router. If it is still unclear, Yak asks in the agent session (see Usage above).

Linear projects are not mapped to repos. Issues often span projects, so a hard mapping is too limiting.

### Issue State Management

Yak manages the Linear issue's workflow state throughout the task lifecycle:

| Event | Issue state |
|---|---|
| Task picked up | → **In Progress** |
| PR opened (CI green) | → **In Review** |
| Research completed, or answered without a PR | → **Done** (only when `linear_done_state_id` is set) |
| Task failed | remains In Progress with a failure activity |

**Automatic states.** With the "Move issues to In Progress and In Review" toggle on (Settings, Linear), no configuration is needed. Workflow states are per team in Linear, so Yak looks them up on the issue's team. On pickup it moves the issue to the team's leftmost `started`-type state. When it opens a pull request it moves the issue to the team's leftmost `started`-type state whose name contains "review" (case-insensitive). Linear fixes the state types but not their names, so a team whose review state has no "review" in its name should set an explicit id. If the team has no matching state, the issue is left where it is.

**Explicit states.** `linear_started_state_id` (`YAK_LINEAR_STARTED_STATE_ID`) and `linear_in_review_state_id` (`YAK_LINEAR_IN_REVIEW_STATE_ID`) take precedence over the automatic lookup. `linear_done_state_id` and `linear_cancelled_state_id` have no automatic fallback and only apply when set. A task with a pull request is never moved to Done by Yak, since a person still has to review and merge it. Configure the state UUIDs in `ansible/vault/secrets.yml`.

### Gotchas

- **Only people with a Yak account start work.** The person who delegates an issue, or replies in the agent session, must have a Yak user with the same email address as their Linear account. Otherwise Yak creates no task and answers in the session: sign in to Yak once with that email address.
- **Delegation is the trigger.** Yak only acts on the initial `AgentSessionEvent.created` from delegation. Re-assigning an already-Yak issue does not re-trigger.
- **Research mode triggers on either the title or a `research` label.** Label changes made *after* the session is created don't re-route the task (session type is decided at creation time) -- but labels present at creation are read from the webhook payload and honoured.
- **Admin install required.** The `app:assignable` OAuth flow requires a workspace admin to approve. Non-admin installs fail at the consent screen.
- **10-second SLA.** Yak posts an acknowledgement activity synchronously during the webhook response to avoid Linear marking the session unresponsive. If the Linear API is slow, that ack may time out -- the run still proceeds.

---

## Sentry (optional)

**Roles:** Input (task creation from Sentry issues).

Yak sets up everything in Sentry itself. You create two tokens once; after that you link Sentry projects to repositories and Yak does the rest. There are no alert rules to create by hand.

### Setup

1. In Sentry, go to **Settings > Developer Settings > Custom Integrations > Create New Integration > Internal Integration**.
2. Set the webhook URL to `https://{your-domain}/webhooks/sentry`. Tick only the **Issue** webhook subscription and leave the others (Errors, ...) unchecked. Yak creates tasks only from the alert deliveries it makes itself; Issue deliveries tell automations that listen for a resolved or regressed issue.
3. Give it these permissions and nothing else: **Alerts: Read & Write**, **Issue & Event: Read**, **Project: Read**, **Organization: Read**.
4. Copy the values into `ansible/vault/secrets.yml`:

   ```yaml
   sentry_auth_token: ...        # the integration's Token
   sentry_webhook_secret: ...    # the integration's signing secret
   sentry_org_slug: acme         # your Sentry organization slug
   sentry_app_slug: yak-ab12cd   # the integration's slug, in its URL. Not a secret
   sentry_sandbox_auth_token: ...  # see step 5
   ```

5. Make a second internal integration with no webhook and only **Issue & Event: Read**, **Project: Read** and **Organization: Read**, and put its token in `sentry_sandbox_auth_token`. The sandbox's Sentry MCP server uses this one. The main token can change alerts, so it never goes into a sandbox. Leave the variable empty and sandboxes get no Sentry server.
6. Re-run Ansible. The environment file and `mcp-config.json` change, so a quick app deploy is not enough (use `./deploy.sh --full` or the full playbook).

### How it works

- **Alerts.** When you link a Sentry project to a repository (see [Repositories](repositories.md)), Yak creates one Sentry alert named `Yak: fix new issues` for that project. It fires for new, reappeared and regressed issues that pass the policy below and calls Yak's integration. Changing the policy updates the alert, unlinking a project deletes it, and turning the job off on the Automations page deletes every alert. Yak also deletes alerts that someone made by hand and that point at its integration, and lists each one on the Observations page. Alerts that point somewhere else are never touched. Yak never calls Sentry while you save a setting: a queued job does it, and an hourly job repairs any drift.
- **Backlog.** Once a day, and once right after you link a project, Yak reads the project's unresolved issues that pass the policy, most frequent first across the repository's projects, and starts threads for them up to the daily limit. Issues that already have a thread are skipped.
- **Limits.** At most **daily limit** Sentry threads start per repository each calendar day (the app's time zone), alerts and backlog together. An alert over the limit is answered and recorded on the Observations page as "Daily limit reached". It does not retry, and the next day's backlog sweep can pick the issue up.

### The policy

| Setting | Default | Meaning |
|---|---|---|
| Minimum level | error | `warning`, `error` or `fatal`: this level and above. |
| Events | 5 | How many events an issue needs within the window. |
| Window | 1 day | `1h`, `1d`, `1w` or `30d`. |
| Daily limit | 5 | Threads started per repository each day. |
| Include backlog | on | Whether the daily sweep starts threads for existing issues. |

An admin sets these defaults on the Automations page, under **Fix new Sentry issues**. Each repository can override any of them in its **General** settings; a field left empty follows the default. The Automations card and the repository page show whether each alert is in sync. If one failed (for example the token lacks **Alerts: Read & Write**, which Sentry reports as a 403), the page shows Sentry's message and a **Try again** button. Without `sentry_app_slug`, alert sync is off and the page says so; the backlog still works.

### Filtering

Yak drops classes of error that never have a code fix:

| Filter | Rejected |
|---|---|
| **CSP violations** | Culprit matches `font-src`, `script-src-elem`, `script-src-attr`, `style-src-elem`, `connect-src`, `img-src`, `media-src`, `default-src`. Title starts with "Blocked". |
| **Transient infra errors** | `RedisException`, `Predis\*Exception`, `php_network_getaddresses`, `context deadline exceeded`, `Connection refused`, `Operation timed out`. |
| **Deduplication** | The `UNIQUE(external_id, repo)` constraint on `tasks` rejects repeat issues. |

### Gotchas

- **Inactive repos are skipped.** If a project is linked to a repository where `is_active = 0`, its alerts are removed and webhooks for it are dropped.
- **Map every project.** Yak matches an issue to a repository by its linked Sentry projects. A project nobody linked is dropped and recorded as "No linked repository". A project belongs to one repository.
- **Rejections are logged, not silent.** Every filtered issue writes a `Sentry issue filtered` debug line to the `yak` log channel with its reason and the event's tag keys. Start there when an issue you expected never became a task.
- **Optional per-event opt-in.** Set `YAK_SENTRY_REQUIRED_TAG` (e.g. `yak-eligible`) to additionally require that tag key on the event. Off by default: the tag has to be set in application code at the moment the error is thrown, so the policy is usually the better place to decide eligibility.

---

## Email (optional)

**Roles:** Input (task creation from forwarded emails). One-way: Yak sends a single acknowledgment and every later step happens in the Yak UI and the starter's Slack direct messages.

Forward an email to Yak's inbound address with a note on top ("Figure out why the error consumption is so high, and whether it's in the geocodio repo"). Yak creates a task: the note is the instruction, the forwarded email and its attachments are the context. Repo detection and the fix or research choice use the note only, with the same `in <repo>:` and `research:` syntax as Slack. When the repo is unclear the task waits for a pick, and the acknowledgment links straight to it.

### Setup

1. Create a [Postmark](https://postmarkapp.com) server.
2. **Inbound:** in the server's inbound stream, set the inbound domain (for example `yak.example.com`) and add an MX record on that host pointing to `inbound.postmarkapp.com`. Set the inbound webhook URL to `https://yak:<password>@{your-domain}/webhooks/email`, with a long random password, and turn on **Include raw email content in JSON payload**. Yak verifies DKIM on that raw message; without it every email is rejected.
3. **Outbound:** verify the sending domain in Postmark (DKIM and Return-Path DNS records). Acknowledgments and address confirmations send from the outbound stream.
4. Add to `ansible/vault/secrets.yml`:

   ```yaml
   email_webhook_password: ...          # the password in the webhook URL
   email_inbound_address: yak@yak.example.com
   postmark_api_key: ...                # server API token; also switches MAIL_MAILER to postmark
   # email_reply_to: no-reply@yak.example.com   (defaults to no-reply@ the inbound domain)
   # postmark_message_stream_id: outbound
   ```

5. Re-run Ansible. The health page's Email row turns green once a real mailer is set.

### Who can send

Every Yak user can forward from their sign-in address. Extra addresses (a personal mailbox, a second domain) are added under **Settings, Profile, Email to Yak**. Yak emails a confirmation link to the new address, and the owner must open it while signed in to Yak before the address counts.

A message is accepted only when all of these hold, checked in this order:

| Check | Dropped as |
|---|---|
| Webhook basic auth matches `email_webhook_password` | 403 |
| The `From` header names exactly one address | `malformed` |
| Not an automatic or bulk message (`Auto-Submitted`, `Precedence: bulk/list/junk`) | `auto_submitted` |
| The From address is a sign-in or confirmed address | `unknown_sender` |
| The inbound address is the envelope recipient or in To, Cc, or Bcc (so replies to the no-reply address never loop back in) | `wrong_recipient` |
| The raw message has one `From` header naming the sender, no duplicated `To`, `Cc`, or `Subject`, and a DKIM signature that Yak verifies itself (`app/Channels/Email/dkim_verify.py`, dkimpy): `d=` exactly the From domain, no `l=` tag, signing `From` and the `To` or `Cc` header that names Yak. The last rule stops someone from replaying a signed email a team member once sent them. | `dkim_failed` |
| The Message-ID has not been seen before | `duplicate` |
| It does not reply to a message that already started a task, or to a Yak acknowledgment | `thread_follow_up` |
| The same person has not forwarded the same mail in the last 30 days (a forward has a new Message-ID, so Yak compares the sender, date, subject and start of the forwarded text). A second forward with the same note gets one reply with a link to the first thread; one with a new note adds the note to the first thread as that person's queued message. Another person forwarding the same mail starts their own thread. | `duplicate_forward` |
| The sender has created fewer than 30 tasks in the last hour | `rate_limited` |

Every drop answers 200 (so Postmark does not retry), is logged to the `yak` channel, and appears on the Observations page with the reason in plain words. Mail from unknown senders and automatic replies is dropped without a reply, so spam to the inbound domain cannot make Yak send email. When mail from a sign-in or confirmed address goes to the wrong address on the inbound domain or fails the DKIM check, Yak emails that address back (at most once per address per reason per hour). A wrong-address reply threads under the original and names the address to use, but only when the email carries a valid DKIM signature for the address it was sent to. Otherwise the sender gets the verification notice, which repeats nothing from the email, so a forged sender cannot turn it into a message from Yak.

### Gotchas

- **CC works once; BCC does not work.** CC Yak on a thread and the first message Yak sees starts a task; later replies in that thread are ignored. A BCC is rejected, because no signed header names Yak.
- **Attachments.** Up to 20 files, each up to 25 MB, become task attachments. Images under 10 KB (signature logos, tracking pixels) are skipped. An image that the text points at (`[image: name.png]` or a `cid:` link) is numbered and shown where it stood; any other file stays an attachment at the end.
- **How the request reads.** The thread shows the note first, then a "Forwarded message" block with the original sender, date and subject. Line breaks and bullet lists are kept, and nothing from the mail is passed on as HTML.
- **Title.** The acknowledgment's title is also the thread's title, unless a person typed one. Threads from every other channel get a generated title when work starts, and again when a plan is proposed.
- **Local testing.** Set `YAK_EMAIL_REQUIRE_DKIM=false` to post hand-made payloads without a signature. Never turn it off in production. The check needs `python3` with dkimpy (Debian package `python3-dkim`, included in the Docker image) and outbound DNS to look up signing keys.

---

## Drone CI (optional)

**Roles:** CI (build result reporting).

### Setup

1. Add to `ansible/vault/secrets.yml`:

   ```yaml
   drone_url: https://drone.yourcompany.com
   drone_token: ...
   ```

2. Set `ci_system: drone` on repositories that use Drone
3. Re-run Ansible

Drone has no outbound webhooks, so Yak polls the Drone API on a schedule (see below). No webhook configuration is required on the Drone side.

Yak supports both Drone and GitHub Actions simultaneously -- each repo specifies which CI system is authoritative via the `ci_system` field. During a migration from Drone to GitHub Actions, update repos one at a time.

### How It Works

1. Yak pushes the branch `yak/{external_id}`
2. Drone triggers a build on the branch
3. `yak:poll-drone-ci` runs every minute and calls the Drone API for each task in `awaiting_ci` on a `ci_system=drone` repo
4. When the latest build on the task's branch settles to `success`, `failure`, `error` or `killed`, Yak processes the result
5. On green, Yak creates the PR. On red, Yak retries once or marks the task failed.

### Gotchas

- **Poll cadence.** CI results surface within ~60s of the Drone build settling. Builds still running are skipped until the next tick.
- **Retry race.** After a retry pushes a new commit on the same branch, the poller ignores any Drone build that started before the task re-entered `awaiting_ci` (with a 60s grace period).
- **Retries use force push** to the same branch -- the PR shows only the final attempt.

---

## Adding A New Channel

Channels are pluggable. Adding a new input source means implementing three interfaces in `app/Channels/Contracts/`:

- `InputDriver` -- parse an incoming event, return a normalized task description
- `CIDriver` -- parse a build result webhook, return pass/fail plus failure output
- `NotificationDriver` -- post status updates back to the source

See [Development: Adding A Channel](development.md#adding-a-channel) for the interface reference and a worked example.
