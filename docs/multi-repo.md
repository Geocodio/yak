# Multi-repo threads

A multi-repo thread works in several repositories inside one sandbox and opens one pull request in each repository that changes. Use one when a single piece of work spans repositories, for example an API change in `acme/api` and the matching client change in `acme/storefront`.

This is different from repository routing, where Yak picks the one repository for an incoming task. See [Repositories](repositories.md) for that.

A public repo never shares a thread's changes with another repo. It joins a private thread as Context, and its work goes to a limited sub-thread. See [Public repos](public-repos.md).

All repositories of a thread belong to one GitHub account: a company repository and a [personal one](repositories.md#personal-repositories) each get their own thread.

## Choose repositories when you start a thread

On the new thread form, the repository picker shows one chip for the primary repository and one chip per extra repository.

1. Pick the primary repository. Its chip shows "Primary" and has no role menu. The sandbox starts from this repository's template, and it lives at `/workspace`.
2. Select "Add repo" and pick another repository. Yak checks access first ("Checking access to ...").
3. Open the role menu on the new chip and choose a role.

| Role | Meaning |
|---|---|
| Changes | Yak edits it and opens a pull request. |
| Context | Yak reads it. Anything it writes there is thrown away with the sandbox. |

In research mode every extra repository is Context, and the role menu is replaced by a fixed "Context" label.

A thread can use up to 6 repositories, the primary one included. At the limit the picker shows "6 of 6 repos".

Yak must be able to reach every repository through its GitHub App. If it cannot, the picker shows "Yak cannot reach acme/docs" with the reason, and you can remove the repository from the thread before you start.

The thread opens as soon as you start it. Until an extra repository is ready, the Environment panel shows it as Queued, Cloning, Running setup or Setup failed. The first start takes longer with several repositories.

![The new thread form with a primary repository and two extra repositories, one Changes and one Context](screenshot-multi-repo-picker.png)

## Where the repositories live in the sandbox

The primary repository is at `/workspace`. Every extra repository is cloned to `/home/yak/extras/<name>`, for example `/home/yak/extras/api`. If two repositories share a name, the second uses `/home/yak/extras/<owner>-<name>`. Claude works across them by absolute path.

## Claude adds a repository during a thread

Claude can add a repository when it finds it needs one, with a role of Changes or Context and a short reason. The conversation shows a card for it ("Adding a repository", then "Added a repository").

Yak adds a repository only if two things hold: the repository is active in Yak, and the Yak GitHub App installation can read it. If either fails, nothing is cloned and the card reads "Could not add a repository" with "Yak cannot clone acme/docs". The card offers "Open repository settings" and "How Yak gets access". Give the GitHub App access to the repository, then ask Claude to add it again.

## Setup status and Retry

Each extra repository runs the same setup as a primary one. The Environment panel lists every repository with its role, its path in the sandbox, and its status. If setup fails, the repository stays cloned and Claude can read it, but builds and tests there may fail until dependencies are installed. The failed row offers three actions:

- "Retry setup" runs setup again.
- "Make it context only" turns a Changes repository into Context. This is offered only while it has no open pull request. Otherwise the panel says "Close its pull request to make it context only."
- "Remove" takes the repository out of the thread (not offered for the primary repository).

## Pull requests

When Claude finishes, Yak opens one pull request in each Changes repository that changed. The pull requests link to each other and list the order to merge them in. Context repositories never get a pull request, and neither does the first repository when nothing changed in it. **Open PR** then opens the pull requests of the repositories that did change. Every branch Yak starts is named `yak/...`, also the branch of a thread that made commits without one. A private thread pushes nothing until its owner publishes it. See [private threads](threads.md#sharing-and-private-threads). A sub-thread in another repository opens its pull request before its sandbox is removed, and a sub-thread stays open while the family has another open pull request. Yak never merges on its own: you review each one, then merge it yourself or ask Yak to merge it once its checks pass (see [Merge a pull request](threads.md#merge-a-pull-request)).

The PRs panel appears when a thread has more than one repository or more than one pull request. For each pull request it shows:

- The repository, pull request number, and state (Open, Merged or Closed).
- A CI badge (CI passing, CI failing or CI running) with a passed-over-total count. Expand it to see each check, and the output excerpt for a failing one.
- "Ask Yak to fix", shown when CI is failing. It sends Claude the failure to work on.
- A line such as "Merge after acme/api#41" when one pull request depends on another.

The thread header shows one button, "4 pull requests", with a dot for each state. It opens the same list in merge order, with **Open all in GitHub** (only pull requests that are still open) and **Copy links**. The list is the same on the main thread and on each sub-thread. Pull requests of a thread you cannot open are left out. The sidebar rows show the numbers too.

Pull requests are listed under "Merge order". The order is a suggestion: Claude sets it, and if you can drive the thread you can move a pull request earlier or later with the arrow buttons. Yak does not enforce it.

Repositories with no pull request (for example Context repositories) are listed under the pull requests with a note.

![The PRs panel with two pull requests, one with failing CI and an Ask Yak to fix button](screenshot-pull-requests-panel.png)

### CI retries

Each repository has its own CI retry budget. When CI fails on one repository's pull request, Yak sends the failure back to Claude to fix, up to `YAK_MAX_ATTEMPTS` times (default 2). A repository that has used its retries does not use another repository's. When the retries run out, Yak notifies you that CI is still failing.

## The Changes panel

The Changes panel has a tab row: "All repos" with the total file count, then one tab per repository. A Context repository's tab is dashed. Its tab explains that no pull request is opened and the files are discarded with the sandbox, and offers to make it a Changes repository so the edits are kept.

![The Changes panel with the All repos tab and one tab per repository](screenshot-multi-repo-changes.png)

## Previews

A thread preview uses the primary repository only. Extra repositories do not contribute a `.yak/preview.yml`. See [Previews](previews.md#thread-previews).
