# Concepts

Read this page first. It explains the few terms the rest of the docs use, and how they fit together.

## Thread

A thread is one piece of work with Claude. Each thread has:

- one sandbox, a private machine where Claude runs your repository's code
- one Claude session, so Claude keeps the whole conversation in mind
- one branch for each repository that changes (a thread can also start with no repository and add one when the work needs it)
- one Claude account at a time, picked when the thread starts

You work in a thread from the dashboard: you read what Claude does, send messages, look at the changes and open pull requests. See [Threads](threads.md).

## Turn

A turn is one stretch of Claude working. You send a message (or a channel creates a task), Claude works until it is done, and the turn ends. A thread has many turns, one after another. Each turn continues the same conversation, in the same sandbox, on the same branch.

## Task

A task is one request that arrived through a channel: a Slack message, a Linear issue, a Sentry alert, an email, a GitHub event or a Drone failure. See [Channels](channels.md).

- Channels create tasks. Each task runs as a turn inside a thread.
- A new task joins the open thread of its conversation. If that thread is closed, Yak starts a new one. A closed thread never reopens.
- The thread log (`/threads/log`) lists every thread. Use it to see what each channel request did. Retry, cancel and move a task on its thread. Use the Threads list to work with Claude.
- A thread you start from the dashboard has a task too, but you rarely need the thread log for it.

## Sandbox

A sandbox is the isolated machine one thread runs in. It is awake while Claude or you use it, and paused when the thread is idle. A paused sandbox stops after a while, and a stopped one is destroyed after a few days. Sending a message to a stopped or destroyed sandbox rebuilds it from the thread's branch and saved conversation, so nothing is lost. See [Threads](threads.md#sandbox-lifecycle-and-restore).

## Main thread and sub-threads

Some jobs need more than one pull request. Then the thread you wrote in becomes the main thread: it plans and answers you, and each part gets a sub-thread with its own pull request. The plan is a card in the main thread, with one row per part. A job that needs one pull request stays in one thread. See [Sub-threads](sub-threads.md#one-job-with-several-pull-requests).

## Subagent or sub-thread

Both do part of the work of a thread. The difference is where they work.

| | Subagent | Sub-thread |
| --- | --- | --- |
| What it is | An extra pair of hands inside this thread | A thread of its own under this one |
| Branch and files | The same as the thread, so the same pull request | Usually its own branch, often its own pull request |
| Who starts it | Yak, which also uses its result | Yak or you, and you can talk to it |
| Where you see it | The **Subagents** panel of the thread | The thread list, under the main thread |

See [Subagents](threads.md#subagents) and [Sub-threads](sub-threads.md).

## Workspace

A thread without a repository works in a workspace: an empty folder in its sandbox, with no remote, branch or pull request. It is hidden from every repository list. Files that Yak hands over from it are shared files. When a repository joins the thread, that repository gets its own branch and pull request. See [Threads without a repository](threads.md#threads-without-a-repository).

## Claude account

A Claude account is the subscription or API key a thread runs on. Yak picks it when the thread starts and never switches it by itself, so cost and usage limits stay with one account. A person can [move the thread to another account](claude-accounts.md#switch-the-account-of-a-thread). See [Claude accounts](claude-accounts.md).

## GitHub account

Yak's GitHub App does Yak's own work: automations, CI fixes and follow-ups. In a turn a person starts in Yak or sends from Slack, the `gh` command in the sandbox acts as that person, with the GitHub account they linked in Yak's settings, so GitHub's own permissions apply. A person who has not linked GitHub sees a Connect GitHub card in the thread. Requests from GitHub comments, Linear or email use Yak's GitHub App, like Yak's own work. On a thread whose work Yak is holding back, `gh` stays read-only even in a person's turn. The person's token ends when their turn finishes. A teammate's shell never sees it: shells (the Terminal panel and `yak ssh`) run as a separate user, `dev`, with no `sudo` and no GitHub credentials, while Claude and its GitHub sign-ins stay with the sandbox user `yak`. See [SSH](ssh.md#who-you-are-in-the-shell). Anyone who can drive a thread can change the code the agent runs, so a person's turn trusts the thread's other drivers the same way a shared branch does.

## Where the work ends

Yak opens pull requests for human review. It never merges or deploys on its own. It merges a pull request only when a person asks, with that person's own GitHub account, once CI passes, and it stops to ask them when anything new comes in first (see [Merge a pull request](threads.md#merge-a-pull-request)). It pushes the default branch or a new tag only when a person in the thread explicitly asks for that push, everyone who asked in the thread has write access to the repository on GitHub, and never past branch protection. You can also look at a running preview of the branch (see [Previews](previews.md)). A person reviews and merges.

## Term map

| Term | Meaning | Page |
| --- | --- | --- |
| Thread | One sandbox, one Claude session, one branch per changed repository, one Claude account | [Threads](threads.md) |
| Turn | One stretch of Claude working on a message | [Threads](threads.md#the-composer) |
| Multi-repo thread | A thread with a primary repository plus extra repositories that Yak changes or only reads | [Multi-repo threads](multi-repo.md) |
| Plan, board | The parts of a job with several pull requests, and the card that shows them | [Sub-threads](sub-threads.md#the-board) |
| Project | Threads that belong together and share files, instructions and decisions | [Projects](projects.md) |
| Subagent | An extra pair of hands Yak starts inside a thread, on the same branch | [Threads](threads.md#subagents) |
| Separate thread | A thread for independent work that Yak starts from another thread when you ask; nothing comes back | [Sub-threads](sub-threads.md#a-sub-thread-or-a-separate-thread) |
| Sub-thread, stack | A thread Claude or you spawn from a main thread, and the group they form | [Sub-threads](sub-threads.md) |
| Preview | The branch's app, served from the thread sandbox or as a branch deployment | [Previews](previews.md) |
| Teleport | Move a thread between Yak and your own computer | [Teleport](teleport.md) |
| SSH | A shell or editor connection into a thread's sandbox | [SSH](ssh.md) |
| `yak` CLI | The command line client and Claude Code plugin | [The yak CLI](cli.md) |
| Claude account | The subscription or key a thread runs on | [Claude accounts](claude-accounts.md) |
| Notifications | Push alerts when a thread needs you | [Notifications](notifications.md) |
| Dashboard | The other pages: costs, analytics, health, settings | [Dashboard](dashboard.md) |
| Yak check | Yak's check of a pull request; a review is what a person does | [Pull request checks](pr-review.md) |
| Video walkthrough | A recorded demo of a change, attached to a pull request | [Video walkthroughs](video-walkthroughs.md) |
