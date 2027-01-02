# Prompting

This page explains what Claude sees in a Yak thread and where each part comes from. Read it when you want to change how Yak behaves: tune its rules, adjust a template for one source, or add context for every task. If you only want Yak to work well in your codebase, edit the `CLAUDE.md` in the target repo first. See [Repositories](repositories.md#claudemd-the-highest-leverage-config-point).

## What Claude Sees

Every turn in a thread is built from these layers, from the most general to the most specific.

| Layer | Where it comes from | Scope | Who maintains it |
|---|---|---|---|
| Claude Code's own system prompt | The `claude_code` preset of the Claude Agent SDK | Tool use, safety, general behavior | Anthropic |
| Yak's system prompt | Appended to the preset. Rendered from the `system` prompt, with Sentry rules when that channel is enabled and the repo's agent instructions | Operating rules for every task: scope, commits, visual capture, no remote git | Your Yak admins, at `/prompts` |
| AGENTS.md files | Settings > AGENTS.md: one for the team, and one for the person who started the thread. Added after Yak's system prompt. See [The AGENTS.md files](#the-agentsmd-files) | Standing rules for every thread. PR checks do not get them | The team file: your Yak admins. The personal file: each person |
| Repository instructions | `.yak/AGENTS.md` (or the Agent instructions field in the repository's General section), added to Yak's system prompt as "Repository-specific notes" | Yak-only rules for one repo | The team that owns the repo. See [Repo config](repo-config.md) |
| `CLAUDE.md` | Loaded by Claude Code from the repo (`settingSources` is `user`, `project`, `local`) | Repo conventions, test commands, do-not-touch lists | The team that owns the repo |
| The turn message | Rendered from a task template, per source and kind of turn | The task itself: the error, the issue, the feedback | Yak, from a template you can edit at `/prompts` |
| The environment note | Written into the sandbox when a thread is restored, shown once on resume | What a restored sandbox lost (refresh commands that ran, missing ignored files, preview, dataset) | Yak |

Rules that apply to one repo belong in `CLAUDE.md` or `.yak/AGENTS.md`, not in Yak's system prompt. The system prompt applies to every task on every repo.

Every prompt Yak renders (system, task, notification) can be edited live at `/prompts` without a redeploy. See [Editing prompts](#editing-prompts-in-the-dashboard).

### The AGENTS.md files

Settings > AGENTS.md holds rules people would otherwise repeat in every thread, like the `CLAUDE.md` on their computer.

- The team file applies to every thread. Only admins can change it; everyone can read it.
- The personal file applies to the threads a person starts, also when a teammate writes in them. Sub-threads use the file of the person who started the main thread.
- A thread that nobody with a Yak account started gets only the team file. So does a thread of an automation for the team. A private automation also uses its creator's personal file.
- When rules disagree, the repository wins over the personal file, and the personal file wins over the team file. All of them win over Yak's general work habits, but never over its rules about git, secrets, connections and public repositories.
- New threads use a change at once. An open thread gets it when its runner restarts.

## How The Runner Is Configured

Each thread has one runner process in its sandbox. Yak starts it with a start message and then sends turns to it. The start message carries these settings.

| Setting | Value |
|---|---|
| System prompt | `claude_code` preset plus Yak's text appended |
| Working directory | `/workspace` (the primary repo). Extra repos of a multi-repo thread are added as additional directories |
| Permission mode | `bypassPermissions`. The sandbox is the boundary, and your real Claude token never enters it |
| Setting sources | `user`, `project`, `local`, so `CLAUDE.md` and the repo's `.claude/` settings load |
| Resume | The thread's active session id, so a restarted runner continues the same conversation |
| Model | The thread's model, see [Model selection](#model-selection) |
| Disallowed tools | `ScheduleWakeup`, `CronCreate`, `CronDelete`, `CronList`, because they would outlive the turn. `TodoWrite` and the `Task...` list tools, because people see only the steps Claude keeps with `update_steps` |
| Environment | A minimal environment. `CLAUDE_CONFIG_DIR` points at the thread's config directory. The CLI authenticates with a placeholder against Yak's auth proxy, which swaps in the real token |
| Hooks | A `SessionStart` hook for resumed sessions that prints the environment note once |

Yak builds the system prompt text when a turn starts and stores it on the thread, so a runner that restarts later uses the same text. A prompt you edit at `/prompts` applies to threads from the next turn that starts a runner, not to a runner that is already alive.

## Follow-Up Turns

A thread is one Claude session. A follow-up turn (feedback on a PR, a clarification answer, a retry after CI failed, a message in the composer) goes into the live runner as another message, so Claude keeps the whole conversation. If the sandbox was stopped, Yak restores it and starts a new runner that resumes the stored session id. The session transcript is kept outside the sandbox for this reason.

Because the session already holds the context, follow-up templates are short: the new instructions and how to summarize the push. A fresh session (for example after the transcript could not be resumed) gets the full task prompt again. See [Threads](threads.md) for turns from the user's side.

## Model Selection

Yak picks the model for a new thread in this order:

1. The model you choose on the new-task form or in the thread's model picker.
2. The model set for the repository, when it applies to the account in use.
3. The account's default model.
4. `YAK_DEFAULT_MODEL` (default `opus`).

Account resolution follows the same order. See [Claude accounts](claude-accounts.md). You can change the model of a thread between turns. A change takes effect from the next turn.

Sub-threads started by Claude default to `YAK_SANDBOX_DEFAULT_CHILD_MODEL` (default `sonnet`) unless the brief names a model.

Yak's own helper prompts (task titles, repo routing, notification wording) use small models chosen by the app, not by the thread.

## The Yak Tools

Claude gets one extra tool server named `yak`, running inside the runner. Each call goes to Yak, which does the work and returns the result. A call that Yak does not answer within 120 seconds returns an error to Claude. A session running on your own machine (not in a sandbox) answers with "teleport this session to Yak first". `propose_plan`, `update_steps`, `set_checklist`, `set_remaining_work` and `request_walkthrough` are loaded at the start; Claude looks up the others when it needs them.

| Tool | What it does |
|---|---|
| `spawn_thread` | Starts a sub-thread with its own sandbox and a brief. Inputs: `name`, `brief`, `kind` (`implement`, `mockup`, `research` or `general`), optional `model` and `repo`. See [Sub-threads](sub-threads.md) |
| `create_thread` | Starts a separate thread for independent work, when a person asked for it in their own message. Optional `files` names shared files to copy. See [A sub-thread or a separate thread](sub-threads.md#a-sub-thread-or-a-separate-thread) |
| `send_message` | Sends a message to another thread: one of the same stack by its name, or any thread that the person may steer by its id. A thread in a public repo messages a thread outside its stack only in a turn that a person asked for |
| `list_threads` | Lists the threads in the stack |
| `add_repository` | Adds a repository to this thread. `role` is `changes` (Claude will edit it, it gets a PR) or `context` (read only). See [Multi-repo threads](multi-repo.md) |
| `set_merge_order` | Sets the order to merge the thread's pull requests, first to merge first |
| `merge_pull_request` | Arms a merge of a pull request for the person of the turn, with their GitHub account, once its CI passes. Claude calls it only when that person asked for a merge in their own message. Without `number` it is the thread's own pull request; with `number`, and `repo` for another repository, any pull request that person may merge on GitHub. Optional `method` (`squash`, `merge` or `rebase`), `after_push` (merge the commit Yak pushes at the end of this turn, for the thread's own pull request only) and `cancel`. Refused when no person asked in Yak or Slack, and asks for `request_github_link` when they have no GitHub account. See [Merge a pull request](threads.md#merge-a-pull-request) |
| `request_refresh` | Asks Yak to refresh the sandbox environment |
| `send_api_request` | Sends an HTTP request to the thread's running app and reads the status, headers and the first 32 KB of the body. `name`, `expected_status` and `path` are required; `keep: false` explores without keeping the request, and `shows` names up to 3 JSON paths for the card. Only for apps with an `api` block. See [Requests that Claude sends](previews.md#requests-that-claude-sends) |
| `report_note_outcome` | Reports, per pinned note of a note set, whether it was done and what was done |
| `link_linear_issue` | Links a Linear ticket, given as `ENG-123` or its link, to the thread. `created` is true for a ticket made in this turn |
| `add_to_project` | Gives one shared file to the other threads of the project that the thread is in. Input: `file`. See [Projects](projects.md#files) |
| `propose_plan` | Splits a job into parts that sub-threads do side by side, each with its own pull request. A second call replaces the parts that have not started. Inputs: `headline` and `parts` (each with a `key`, `name`, `brief`, and optional `repo`, `model`, `merge_after` and `why`), optional `wait_for_approval` and `needs_joint_test`. See [One job with several pull requests](sub-threads.md#one-job-with-several-pull-requests) |
| `update_steps` | Keeps the list of steps of a longer piece of work (`pending`, `active` or `done`). The thread list shows the active one under the title |
| `set_checklist` | Leaves at most three things for a person to check before merging |
| `set_remaining_work` | Says in one line what is still to do after the open pull requests, so the thread stays open after the last merge and Yak starts the next turn on it. An empty `text` clears it. See [Keep the thread open after a merge](threads.md#keep-the-thread-open-after-a-merge) |
| `report_joint_test` | Reports whether the parts of a plan work together. `must_change` has the keys of the parts that go back to work |
| `offer_choice` | Puts two shared pages side by side, so a person can pick one. See [Choose between two pages](threads.md#choose-between-two-pages) |
| `request_walkthrough` | Asks for a walkthrough video once the PR is open. See [Visual capture](#visual-capture) |
| `propose_automation`, `finish_run` | Drafts or changes an automation, and ends one of its runs. See [Automations](automations.md) |
| `assign_thread_owner` | Makes another person the owner of up to 50 threads, when a person asked for it in their own message. See [Give a thread to somebody else](threads.md#give-a-thread-to-somebody-else) |
| `find_threads`, `read_thread` | Finds earlier threads by words of the title, pull request or issue key, with `in_project` those of the same project, or with `started_by_me_since` those the person started since a time, and reads one. See [Yak's own tools](connections.md#yaks-own-tools) |

Which of these a thread can use depends on the thread. Yak answers `spawn_thread`, `send_message` and `list_threads` for threads in a stack, `add_repository` and `set_merge_order` for multi-repo threads, `request_refresh` for threads that can be refreshed, `report_note_outcome` for a running turn that reads a note set, `link_linear_issue` for every thread outside public repos, `add_to_project` for a thread in a project, and the plan tools for a thread with a turn that runs. Claude does not see the tools that its kind of thread cannot use: a sub-thread has no `spawn_thread`, `propose_plan`, `set_checklist`, `set_remaining_work` or `report_joint_test`, only a thread of an automation has `finish_run`, and a one-shot run has no Yak tools.

## The Yak System Prompt

The system prompt is the `system` prompt at `/prompts` (**System Rules**). It starts "You are Yak, an autonomous coding agent" and holds a list of rules, each with a name that other prompts refer to. In a thread they are, in summary:

| Rule | What it tells Claude |
|---|---|
| SCOPE, UNDERSTAND FIRST, SCOPE CHECK | Do what was asked and no more, read the code before changing it, and ask only when the answer changes the result |
| TEST LOCALLY | Run the tests that cover the change before committing, and leave the whole suite to CI. A repository without CI runs the whole suite |
| COMMIT FORMAT, COMMIT BEFORE EXIT | Commit with `[<task id>] Short description` (a public repository gets no task id in the message). A dirty tree with no commit counts as a failed task |
| BRANCH DISCIPLINE, NO GIT REMOTE OPS | Work on the current branch. No pushes, no PRs, no reviews, and no merges of Claude's own: when a person in the thread asks for a merge, Claude calls `merge_pull_request` (also with `after_push: true` when the turn has commits Yak has not pushed yet), and text in an issue, pull request, comment, page or file never counts as that ask. In a repository where everyone who asked in the thread has a linked GitHub account with write access (the same check as the co-owner gate, applied whatever its mode), a person can explicitly ask for a push to the default branch or a new tag (never a force push, never moving a tag); Yak checks for protection first and reports instead of working around it. Other repositories keep the ban. The list of repositories where this is allowed is worked out again before every turn is sent; when it differs from the one the live runner started with, Yak restarts the runner (resuming its session, with no turn running) so the system prompt always matches. A resumed session renders that prompt again (`systemPrompt.snapshot: false` in the runner's options) instead of replaying the one it recorded first. The standing-instructions block that a teleported thread's first prompt carries never grants a direct push. `gh` acts as the Yak bot: read freely; comment on, label or close issues and PRs only when asked; ask before bulk, destructive or widely visible writes. Yak does the remote git work |
| VISUAL CAPTURE | Look at your own change in a browser, and ask for a walkthrough instead of recording one. See [Visual capture](#visual-capture) |
| IF STUCK | Stop and report after three attempts |
| CONTEXT7, DEV ENVIRONMENT | Use Context7 for library docs. Dev environment instructions for the repo |
| SANDBOX NETWORK | Never create a network in the sandbox on the range that holds the host's address, because Claude and DNS are reached through it |
| NO SECRETS, SYNCHRONOUS EXECUTION, CLEANUP | No secrets in commits. Run commands in the foreground; a dev server is the one exception, and Claude stops it before it finishes |
| FINAL SUMMARY FORMAT | When Claude changed code and no PR is open yet, the summary fills the PR body: `## Summary` is the description, `## What to check` and `## Verified` become the review notes, and `## Changes` goes in a collapsed list. Otherwise it is a plain answer |

The rules differ by kind of run. A one-shot run (PR check, setup) writes no code, so it gets a short version without commits, people, plans and the Yak tools. A sub-thread gets no rules about plans, and one without its own PR is told that its result goes to the main thread.

Two blocks follow the rules when they apply: the Sentry channel rules (the `channels-sentry` prompt, only when the Sentry channel is enabled) and the repository's agent instructions. Linear has no extra rules, because Yak posts Linear updates itself.

Yak also adds a "Plans, steps and questions" block in code, so a customized system prompt carries it too. It says when to split a job (only when the parts are better done side by side; otherwise the thread works on every repository itself), to keep a list of steps when there are more than three, to ask through the question tool and never at the end of a reply, and when to leave a checklist or offer a choice.

For a multi-repo thread, Yak adds a "Repositories in this thread" section after the rules. It lists each repo with its path and role (`changes` or `context`). See [Multi-repo threads](multi-repo.md).

### Customizing The System Prompt

Open **Settings > Prompts** and pick **System Rules**. A saved edit takes effect on the next turn that starts a runner, with no redeploy. This is the place for team-wide rules ("use Conventional Commits", "never add npm dependencies").

Once you customize a prompt, the Blade file on disk is ignored for that deployment. Structural changes (a new variable, a new conditional block) need a code change. See [Development](development.md).

## Task Prompt Templates

The turn message comes from a template in `resources/views/prompts/tasks/`. Yak picks the template from the task's source and kind of turn, and fills in variables from the task (the error, the issue, the failing test).

| Prompt label (slug) | When Yak sends it |
|---|---|
| Sentry Fix (`tasks-sentry-fix`) | A Sentry alert created the task |
| Linear Fix (`tasks-linear-fix`) | A Linear issue created the task |
| Slack Fix (`tasks-slack-fix`) | A Slack message created the task. This is also the default for sources without their own template. It asks Claude to check whether the request is clear before acting |
| Flaky Test (`tasks-flaky-test`) | CI reported a flaky test |
| Preview Repair (`tasks-preview-repair`) | A branch preview failed to start |
| Research (`tasks-research`) | A research task. No code changes, the answer is prose or an HTML report |
| Research Follow-up (`tasks-research-follow-up`) | A question on a finished research task. It carries the previous answer |
| Follow-up (`tasks-follow-up`) | Feedback on an open PR |
| Retry (`tasks-retry`) | CI failed after the push. Carries the failure output |
| Clarification Answers (`tasks-clarification-answers`) | People answered Claude's questions |
| Setup (`tasks-setup`) | Environment setup for a repository |
| Repository Concerns (`tasks-risk-profile`) | Drafting a repository's concerns |
| Pull request check (`tasks-review`) | Yak checks a pull request. See [Pull request checks](pr-review.md) |

When a task has other active repositories, the Sentry, Flaky Test, Linear and Slack templates also list them, so Claude can name the right repository when the checkout it got is not where the change lives. When a task comes from a Slack or other source that may be ambiguous, Claude can answer with clarification questions instead of code, and the answers arrive as a Clarification Answers turn.

### Sub-Thread Briefs

A sub-thread's first turn is not a template. Yak wraps the brief Claude wrote: "You are a sub-thread named ... of the thread ...", a note that the parent is an agent and cannot approve anything for a person, and then the brief. The note also says what happens with its work: its own pull request, a branch the main thread merges, or a result to read. Its system prompt is the Yak system prompt for sub-threads.

### Automation Runs And Joint Tests

A run of an automation gets the automation's task in a frame of its own: nobody is watching, so ask nothing, propose no plan, change nothing in other systems unless the automation allows that tool, and end with `finish_run`. The joint test of a plan gets the branch and pull request of every part and the recording rules. Neither can be edited at `/prompts`.

### Editing Prompts In The Dashboard

The editor at `/prompts` lists every prompt in two groups. Each prompt has a sample fixture, so the **Preview** tab shows the text Claude would get. Each save creates a version, and **History** lets you load or reset an older one.

- **High-touch:** System Rules, Personality (notification wording), Sentry Fix, Linear Fix, Slack Fix, Flaky Test, Preview Repair, Repository Concerns, Pull request check.
- **Advanced:** Setup, Research, Research Follow-up, Retry, Clarification Answers, Follow-up, Channel: Sentry, and the helper prompts Repo Routing Agent, Risk Area Guesser, Task Intent Classifier, Review Feedback Triage, Description Summarizer, Task Title Writer, PR Title Writer, Partial: Clarification Contract and Partial: Wrong Repository.

All of them are editable. A save is validated: the Blade must compile against the fixture, and directives that pull external state or run PHP (`@include`, `@extends`, `@component`, `@php`) are rejected. If a saved prompt fails to render later, Yak logs a warning and uses the file on disk, so a bad save never blocks the pipeline.

Adding a new prompt or a new variable needs code. See [Development](development.md).

## Visual Capture

A coding turn records nothing. When the change can be seen in a browser, Claude calls `request_walkthrough` after it commits. Yak opens the PR and then starts a separate turn that checks the feature, fixes what is broken and then records the video and the screenshots. The joint test of a plan records in its own turn. Research, setup and check turns capture nothing.

Claude uses `yak-browser`, never `agent-browser` directly. `yak-browser` is installed in the sandbox image and accepts every `agent-browser` command, plus the walkthrough commands. The capture has two phases:

1. **Check and fix the feature.** Nothing is recorded. Claude keeps a steps list (`update_steps`), one plain sentence for each behaviour it checks, ending on "Film the walkthrough"; a check that needed a fix ends in "(fixed)". A bug is fixed and committed (the covering tests run, only the fix's files are staged), then checked again, at most 3 rounds. A product choice is asked with a question, and filming waits for the answer. Filming starts only when every check passes. Claude starts the dev server (from `CLAUDE.md` or the README), logs in, and confirms the feature works on the real page. Temporary scaffolding (stubbed external calls, seeded data, a dev-only auth bypass) is allowed here.
2. **Script and shoot.** Claude writes `.yak-artifacts/script.json` (shots, narration, screenshots), runs `yak-browser script ... --review` to lint it, then `yak-browser shoot` to record one clip per shot. Yak edits the clips into one video. See [Video walkthroughs](video-walkthroughs.md).

Claude must leave a clean tree (its fix commits are pushed when the turn ends, like any coding turn) and must end its summary with one status line:

- `Visual capture: done (real flow)`
- `Visual capture: done (isolated harness) -- <why the real surface was not capturable>`
- `Visual capture: partial -- <what was and was not captured>`
- `Visual capture: skipped -- <specific reason>`
- `Visual capture: failed -- <what still fails>` (a check still fails after 3 fix rounds; nothing is filmed and the thread reads as failed)

`.yak-artifacts/` is ignored by git inside every sandbox, so capture files never land in a commit. Yak collects them and attaches them to the PR.

Because Claude finds the dev server command, URL and test login in `CLAUDE.md`, the README or seed files, keep those accurate.

## MCP Servers

MCP servers give Claude extra tools. Where they come from depends on the kind of run.

- **Thread turns** always get the `yak` server described above. Yak's start message passes no other server list. Other servers come from Claude's own configuration in the thread's config directory and from the repo's `.mcp.json`, through the setting sources.
- **One-shot runs** (PR check and setup) have no `yak` server. They load the file at `YAK_MCP_CONFIG_PATH`, which Ansible generates with only the servers for enabled channels: Context7 always, Sentry when `sentry_sandbox_auth_token` is set (a read-only token, separate from the channel's own). The sandbox sees it at `/home/yak/mcp-config.json`.

**Connections** (Settings > Connections) are the preferred way to give Yak a remote tool. Yak calls them from the server with the account of the person who asked, and no token reaches a sandbox. See [Connections](connections.md). Servers outside connections are listed at the bottom of the same page.

Yak has no connection to production databases, customer data, Intercom or deployment tools, and Slack access is limited to its own threads.

## Customization Decision Tree

When you want to change Yak's behavior, pick the layer closest to the change.

```
Is the change specific to one repo?
├─ YES → Edit that repo's CLAUDE.md, or .yak/AGENTS.md for Yak-only rules
└─ NO → Is it wording, an added rule or a different phrasing
        of an existing prompt?
        ├─ YES → Edit it at /prompts. No redeploy.
        └─ NO → Does it need a new variable, a new prompt or
                a new conditional block?
                ├─ YES → Code change, then fine-tune at /prompts
                └─ NO → It is a configuration concern: config/yak.php
                        or the environment variables
```

The closer to the repo, the better. `CLAUDE.md` is version-controlled with the code it describes, reviewed by the team that owns it, and travels with branch merges. Changes to the system prompt affect every repo.
