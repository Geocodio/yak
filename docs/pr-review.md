# Pull Request Checks

Yak can check pull requests on every enabled repository. Yak checks and people review: what Yak does with a pull request is its **check**, and a **review** is what a person does (see the [review page](dashboard.md#review-a-pull-request)). When a PR is opened or marked ready for review, Yak starts a check. It runs as a one-shot Claude run, not in a thread: Yak clones a sandbox from the repository's template, checks out the PR head, runs Claude with a rubric, posts the result to GitHub and destroys the sandbox. The run uses the account of the repository's **Reviews** route (see [Claude accounts](claude-accounts.md#routing)). The output is a line-level GitHub review with `suggestion` blocks where they fit.

## The Check On A Commit

The check that Yak posts on a commit is **Yak check**. Before, it was **Yak review**. If a repository's branch protection or ruleset requires `Yak review`, an admin of that repository must change it: in GitHub **Settings**, **Branches** (or **Rules**), remove `Yak review` from the required status checks and add `Yak check`. Until then, merges there wait.

To ask for a check from GitHub, comment `/yak check` on the pull request. `/yak review` still works.

## What Runs By Itself And What Needs You

Yak checks a pull request, fixes what it finds and checks the fixes, until nothing is left. The fixing part needs a thread that holds the pull request. It does not matter who opened the pull request.

### When a check starts

| Trigger | What Yak checks | Needs a thread |
|---|---|---|
| The pull request is opened, reopened or marked ready for review | Everything | No |
| Yak pushed its fixes | The new commits | Yes |
| Other new commits, once the thread has been quiet for 10 minutes. Not while Yak has stopped and waits for you, and not for a clean merge of the default branch (see below) | The new commits | Yes |
| **Check now** or **Check again** in the thread, `/yak check`, or **Re-request review** on GitHub | The commits since the last check | Only for the buttons in the thread |

You can ask for a check at any time, unless one is queued or running or Yak is fixing. Yak does not check pull requests from forks, repositories with the check off, or authors who may not start Yak (see [Limitations](#limitations)). Yak checks a draft only when you ask. It never retries a check that stopped until a person asks.

Yak never checks the same commit twice by itself. A check that you ask for runs, and so does a retry of a check that failed.

Yak also skips the check when the last check was clean (nothing open but nits) and the new commits only merge the default branch into the pull request, with no conflict to resolve. The pull request keeps the status that check gave it. Yak checks each merge commit byte for byte: a file that only the default branch changed must be that branch's file, and a file that both sides changed must be what git's own merge gives. A merge where somebody resolved a conflict or edited a line is checked, and so is anything Yak cannot compare. Yak still checks such a merge when its own approval was standing, because a new commit withdraws the approval. A pull request that no thread holds gets no `Yak check` on the skipped commit, as after any other push that Yak does not check.

### When Yak fixes by itself

Yak starts to fix when all of these are true:

- A thread holds the pull request.
- The item comes from Yak's check, or from a review that a teammate submitted. The teammate must be allowed to start Yak.
- The fix is clear. When more than one option is fine, Yak picks one and lists it under **Yak's choices**, where you can revert it or pick another option.

Nits (`consider`) do not count as open work. They start no fix and no check, and they do not keep a pull request from **Ready to merge**. Yak fixes them only in a turn that also has a must-fix or a should-fix, or when you press **Fix it**. A question is not a nit, and a teammate's feedback always counts.

A message you send goes first: Yak finishes the fix it is on, does what you asked, then goes on with the other fixes.

### When you step in

| Status | Why | What you do |
|---|---|---|
| **N questions for you** | The answer changes what users see, data, security, cost or the scope of the pull request. The other fixes go on | Answer |
| **N fixes need your call** | Yak fixed the finding twice and the next check still found it. Everything else goes on without you | **Try again** or **Don't fix** on the finding, or write how you want it fixed |
| **N fixes did not work**, **N not fixed** | The tests failed on the fix, Yak could not push, or Yak stopped after 8 rounds. The bar names each open finding and why it is not fixed; the Feedback tab shows every try. A finding that waits for an answer is not counted | **Try again** or **Keep fixing**, or **Don't fix** on an item |
| **Paused at the usage limit** | The Claude account reached its limit | **Continue**, after the reset |
| **N to fix** | Yak cannot start. The status says why, such as *Waits for a Claude account* | Remove the cause; Yak then goes on |
| **Yak could not finish its check** | The check stopped before it finished | **Retry** |
| A reply waits for you | A teammate asked a question, or Yak does not want to make a change they asked for | Read the answer, change it if you want, and press **Send as you** |
| **Two people want different things** | Two teammates ask for the opposite on the same lines | Choose whose way it is and say why |
| **A comment from outside** | Somebody who may not start Yak wrote on the pull request. Yak does nothing with it | **Let Yak fix it**, **Reply** or **Leave it** |
| Yak is not sure what a teammate wants | The comment can be a request or only a remark | **Let Yak fix it**, **Reply** or **Don't fix it** |
| **Ready to merge** | Yak checked it, CI passed, approvals are in | **Merge**. Yak merges only when a person asks |

Yak fixes every new must-fix and should-fix finding by itself, also in a later round. When a fix did not work, the next one starts from what the first one missed. After 8 rounds Yak stops, so the fixing never goes on without end. The rounds count from the last time a person answered or pressed **Keep fixing** or **Try again**, a teammate submitted a new review, or a check found nothing. A message in the thread does not restart them. A check after the first one reads the new commits and the code around them, not the whole pull request again. When you answer some questions, the others stay open. A question closes when Yak fixes its finding. When a sub-thread asks, **Answer** on the main thread opens the sub-thread. Without a thread, Yak checks the pull request when it opens and leaves the fixes to you: start a thread from its review page, or reply to a finding with `/yak`.

## Enabling It

Open the repository's **Yak check** section (see [Repositories](repositories.md#the-repository-page)) and switch on **Check pull requests**. A dialog asks whether to check the open PRs too. Kept ticked, it queues a check for every open, non-draft PR as soon as you confirm. Later, the **Check open PRs** button does the same. You can also set `review.enabled` in `.yak/config.yml` (see [Repository config](repo-config.md#configyml)), which locks the toggle to the file value.

After that:

- Opening a new PR triggers a full check.
- Marking a draft PR ready-for-review triggers a full check.
- Reopening a closed PR triggers a full check.
- Pushing new commits triggers a check of those commits only when a thread holds the PR, and only once the thread has been quiet for 10 minutes. While Yak has stopped and waits for you, press **Try again** or **Check now**.

Draft PRs are skipped.

Yak checks PRs authored by the Yak app bot when `YAK_PR_SELF_REVIEW_ENABLED` is enabled (the default). They cannot receive approval or a change request from that same app identity.

## Asking For Another Check

When you're ready for a fresh pass, click **Re-request review** next to the Yak bot in the PR's Reviewers sidebar on GitHub. Yak runs an **incremental** check: only the commits since its last check are considered. If Yak has not checked the PR before, it falls back to a full check. Force-pushes between checks also fall back to a full check automatically. A comment with `/yak check` does the same.

The button is GitHub-native and only appears after Yak has submitted at least one GitHub review on the PR. In the dashboard, **Re-run check** on the PR's page under **Yak's comments** runs another check.

## Asking Yak To Fix A Finding

Reply to a Yak finding with `/yak` and a request, for example `/yak fix this please`. Yak commits the fix on top of the PR's branch, including on a PR a person opened, and replies in the thread with the commit. It never force-pushes and never edits the PR description. See [Follow-ups on PRs Yak did not open](channels.md#on-prs-yak-did-not-open) for the details.

## Path Filters

Yak leaves some paths out of its check by default: `vendor/**`, `node_modules/**`, `public/build/**`, `public/hot`, `storage/**`, `*.min.js`, `*.min.css`, `.idea/**` and `.vscode/**`. The list is the host's `pr_review.default_path_excludes` setting. Migrations and lockfiles are not excluded: migrations contain real logic, and lockfile diffs can surface dependency bumps the author did not mention.

Where the repository's list comes from, in order:

1. `review.exclude_paths` in `.yak/config.yml`. When the key is present it replaces everything else, and **Check path filters** in the Yak check section shows the file value read-only with a **Propose a change** link.
2. The list saved in the Yak check section: add patterns with **Add pattern**, remove a pattern with its x, or choose **Reset to defaults**.
3. The host defaults above.

Patterns support `*`, `**` and `?` like `.gitignore`. Yak filters the changed-file list before it builds the prompt and also drops findings on excluded paths, so a stray finding in `vendor/` never posts.

## Interpreting The Findings

Each comment has three pieces of metadata:

| Field | Values | Meaning |
|---|---|---|
| Category | Correctness, Security, Data, Compatibility, Ticket Alignment, Tests, Performance, Conventions | What kind of issue this is, in the order Yak hunts for them |
| Severity | `must_fix`, `should_fix`, `consider` | How important |
| Suggestion | yes/no | Whether the comment contains a 1 to 10 line code suggestion block |

Comments are written like a senior engineer's inline GitHub comments: one sentence that names the concrete failure, with `nit:` marking the optional ones. Yak does not post a review report, a summary of what the PR does, or a list of what it tested. A clean check posts a body that says `LGTM` and nothing else. Findings whose line falls outside a diff hunk are folded into the review body; `consider` findings that can't be posted inline land in a collapsed "Nitpicks" block.

Every body that Yak posts ends with a collapsed **For the reviewer** block. It is written for the human doing the intent review, not the author: what the PR does, how it covers the Linear ticket's requirements, risk areas worth a human question, and what Yak verified in the sandbox versus what it could not check. Open it before you start your own review.

Yak records a **verdict** (`Approve`, `Approve with suggestions`, or `Request changes`) for the dashboard. By default, what Yak posts is a GitHub comment review. Opted-in repositories can use the risk policy below to submit approvals or change requests. Merging always remains a human action.

The findings panel labels the model verdict separately from the actual GitHub
review event. It shows risk, subjective confidence, policy reasons, and expandable
signals and observed evidence. Shadow recommendations are explicitly labelled and
never displayed as an approval that was submitted.

## Deep Check

Every pull request gets the first check. A deeper second pass follows when the change warrants one. Set `review.deep.enabled: false` in `.yak/config.yml` (see [Repository config](repo-config.md#configyml)) to turn it off for a repository. The first check posts right away and never waits for the deep one. While the deep check runs, the **Yak check** on the commit stays in progress.

![How a deep check runs](deep-review-flow.svg)

### When it runs

After the first check, a planner decides. Any one of these starts a deep check:

- the first check found a `must_fix` outside the excluded paths
- the first check asked for a closer look
- the change has 1,000 or more changed lines of code (`YAK_PR_REVIEW_DEEP_LARGE_CHANGE_LINES`). Tests, docs, lockfiles, fixtures and generated files are not counted
- the change touches a concern from `.yak/risk-profile.yml`, or Yak cannot tell how risky it is

A change that touches an `always_human` concern counts as **critical**. A deep check is the largest single use of a Claude account, so when the account is at 80% or more of its 5-hour window (`YAK_PR_REVIEW_DEEP_MAX_ACCOUNT_USAGE`), it waits for the reset. Each account also runs a limited number of deep checks at once (2 unless you change it, see [Claude accounts](claude-accounts.md#turn-limit-per-account)).

### The specialists

A lead agent (Opus) dispatches the specialists in parallel. Each hunts for one kind of defect and reports candidates in plain text. Four run on every deep check. The other four run when a changed file matches their paths, or when the lead judges from the diff that they apply.

| Specialist | Model | Runs | Hunts for |
|---|---|---|---|
| logic | Fable | always, 2 times | wrong results and wrong state: boundaries, null and empty cases, inverted branches, swallowed failures |
| security | Opus | always | missing authorization, dropped tenant scoping, mass assignment, user input reaching queries, paths, shells or URLs |
| tests | Sonnet | always | tests that pass with the change reverted, assertions that cannot fail, tests mocked until they prove nothing |
| conventions | Sonnet | always | breaks of the rules in `CLAUDE.md`, `AGENTS.md` and linter config, and of the patterns the code around them follows |
| data | Opus | migrations, models, seeders, SQL | migrations that lock or rewrite live tables, irreversible `down`, destructive drops, unbatched backfills |
| deployment | Opus | config, env, Docker, CI, jobs, console, dependency files | the minutes when old and new code run side by side, new config with no default, changed queue payloads and cache formats |
| compatibility | Opus | routes, API resources, events, API controllers, schemas | callers the diff did not update, a second path to the same outcome, changed API and payload contracts |
| performance | Opus | when the lead sees queries, loops, request handlers or outside calls | N+1 queries, unbounded results, queries on unindexed columns, slow work on the request path |

On a large change, each specialist that is certain to run gets one run per part of the changed files (at most 6), so every file is read. Logic also gets one run that follows what the parts pass to each other. A specialist names the files it did not read, and the lead sends another one for them. A deep check of a very large pull request therefore takes longer and uses more of the account.

On a smaller critical change, logic and security run 3 times (`YAK_PR_REVIEW_DEEP_REPEAT_RUNS`). Each run reads the changed files in a different order, so the runs do not all stop in the same place. `YAK_PR_REVIEW_DEEP_MODEL_<NAME>` changes a specialist's model and `YAK_PR_REVIEW_DEEP_LEAD_MODEL` the lead's. Deployment findings are filed under Compatibility. Ticket alignment stays with the first check.

### Proof

The lead merges every candidate with the first check's findings. The merged list is a union, not a vote: a defect one run found counts until it is tested, and agreement between runs only moves it up the queue. The lead then proves each candidate in the sandbox, one at a time, most severe first. It runs a failing test or a short script where it can, and traces the code path file by file where it cannot. Each candidate ends with one outcome:

![What each proof outcome does](deep-review-outcomes.svg)

An unproven candidate becomes a question only when the failure hangs on a fact the repository cannot show, such as production data, the deploy order, or what another system sends. When several candidates hang on the same fact, they become one question. How rare a trigger is does not make a question: when the code shows the failure can happen, it is a finding, with a severity to match.

The deep check posts as a second GitHub review. Its verdict covers both checks together: any `must_fix` still standing gives **Request changes**, any `should_fix` gives **Approve with suggestions**, and otherwise **Approve**. On the review page in the dashboard, the pipeline shows why the deep check ran, which specialists it started and how each proof went.

## Risk-based approval (opt-in)

By default Yak's check is a GitHub comment. A repository can opt in to approvals. Yak never merges. Start with **Shadow** on one repository and compare its decisions with human reviews before using **Enforce**. The score and confidence thresholds are starting heuristics, not calibrated probabilities.

### Settings

Set these under **Auto-approval**, or in `review.approval` in `.yak/config.yml` (a key in the file locks its field). Nothing is on by default.

| Setting | Meaning | Default |
|---|---|---|
| Approval mode | **Off** (comments only), **Shadow** (record what Yak would decide) or **Enforce** (submit eligible approvals) | Off |
| Allowed paths | Only changes inside these globs can be approved | none |
| Additional blocked paths | Always need a human. Added to Yak's hard floor, never replacing it | none |
| Required checks and commit statuses | CI checks and statuses that must pass. In the dashboard a check needs its name and trusted GitHub App ID, a status its context and trusted creator ID. A file lists check names only, matched whichever app reported them | none |
| Maximum changed files | | 5 (1 to 100) |
| Maximum changed lines | | 150 (1 to 5000) |
| Maximum risk score | | 30 (0 to 30) |
| Minimum model confidence | | 80 (80 to 100) |

At least one trusted CI source is required for approval. The hard floor always needs a human: the files that control Yak itself (`.yak/**`, CODEOWNERS, `AGENTS.md`, `CLAUDE.md`), CI and Docker or infrastructure config, migrations, secrets and auth config. Business code such as billing or auth is judged by the repository's concerns instead. Settings never come from the PR branch.

### Concerns

Concerns are the kinds of change a human must look at before Yak approves. They live in `.yak/risk-profile.yml` (see [Repository config](repo-config.md#risk-profileyml)) and are managed on the repository's **Approvals** page. Without a concerns file on the default branch Yak never approves. Choose **Draft concerns** and Yak runs a research task, then opens a PR with the file. Merging the PR approves the concerns. The prompt is editable at **Prompts**, `tasks-risk-profile`.

### How the decision works

The reviewer rates five things from 0 to 4: impact, blast radius, behavior change, verification strength and context completeness. Yak computes the risk score as the highest of `impact*25`, `blast_radius*20`, `behavior_change*15`, `(4-verification_strength)*20` and `(4-context_completeness)*20`. A change that touches an `always_human` concern, or whose concern check is unsure or failed, needs a human whatever the score. Approval needs a score of at most the maximum (30 by default) and every other gate. Model confidence is a separate self-reported number. It cannot lower risk. Missing or malformed signals give an unknown score, which blocks approval.

Yak approves only after a full, clean check of a low-risk change within the file and line limits. All PR files count, including excluded paths. These need a human:

- unknown or blocked paths, and deleted or renamed files
- missing or truncated diffs
- modified or removed existing tests, and added skips or TODOs
- code changes with no added tests (test paths are a host setting, `pr_review.approval_test_paths`)
- prior findings still open, or a check that was not full

A concrete `must_fix` finding on an otherwise eligible PR gives a Request changes review, unless the only one sits in an excluded path the author never sees. That case blocks approval and stays a comment. Other concerns give a comment.

Before it approves, Yak checks the live head and base commits, the base branch, PR state, that the head is in the same repository, the file count, resolved review threads and the configured checks and statuses. Pending, skipped, failed or missing CI blocks approval. If CI finishes after the review, request another check. Yak schedules nothing in the background. Repeat checks of an opted-in repository always run in full.

The base branch must have at least one required status check, through branch protection or a ruleset, and the GitHub App must be able to read the branch. If it cannot, Yak holds the PR and says so. Yak withdraws its own approval when new commits are pushed, so GitHub's "dismiss stale approvals" setting is not required. Yak never changes branch protection. A PR with auto-merge enabled is ineligible. The approval is pinned to the commit Yak checked, so new commits need a fresh approval. A rejected submission falls back to a comment, with no second approval attempt.

The same GitHub App cannot approve its own PRs. PRs that Yak opened stay comment-only, even in **Enforce**. The body that Yak posts and the review page show the decision and reasons. The findings panel on the review page labels the model verdict separately from the real GitHub review event. Shadow recommendations are labelled and never shown as a submitted approval.

If you customized the check prompt, keep the Risk signals section from the default prompt. Without it, no signals arrive and approval is blocked.

### Feedback in threads

For a pull request a thread holds:

- What teammates write joins the items of the thread: reviews, comments on a line, the text of an approval and comments on the pull request itself. A review or comment that starts with `/yak` acts directly, except `/yak check`, which asks for a check.
- Yak checks new commits once the thread has been quiet for 10 minutes. For every pull request, no automatic check (quiet period, all threads resolved, GitHub's re-request) retries one whose last run stopped; `/yak check` and **Re-run check** still do.
- Yak resolves its own review threads once they no longer apply: a fix a later check confirms, a finding it withdraws (after a short retraction), one the deep check refutes, and one answered "won't fix" (after the reply). Threads of findings still outstanding or untouched stay open. A failed resolve is logged and never stops the check.
- A later check confirms fixes that Yak already replied to without replying again. It replies only when its verdict differs.
- When GitHub refuses a reply on an earlier finding, the next check sends it, and resolves the thread if the finding is closed.
- Should-fix findings and nits answered "won't fix" count as closed for approval. A must-fix answered "won't fix" still holds the approval for a person. Findings answered "won't fix" stay out of the prompt until their lines change.
- Yak approves a pull request a person opened when its own commits there are only review fixes from this loop. A fix that the pull request's own author asked for, and any other commit by Yak, needs a person's approval.
- A deep check of an older commit that has not started is cancelled when a newer round starts; what it proved reaches the new round as hints.

### The check in a thread

The header, the bar above the message box and the **Feedback** tab show where the pull request stands. [What Runs By Itself And What Needs You](#what-runs-by-itself-and-what-needs-you) lists when each step starts.

- **Fix turns.** Yak fixes the open items in a turn of its own, which shows in the conversation as a Yak check with its round. A turn fixes every item it can settle from the code, the findings and the thread, pushes, replies and starts the next check. A walkthrough that is due waits until the check is done.
- **Feedback tab.** One sentence on top says what must still happen before the merge, with at most one button. Below it is a part for each person, the newest review first, and then what Yak found. Each comment says where it stands in words. It opens in place with its code and its discussion. The filters show one person, Yak or CI. With several pull requests, the tab shows one at a time. The tab in the header shows the picture of the person who waits and the number of open comments. For what Yak found, **Fix it**, **Don't fix**, **Try again** and **Revert** act at once, and **Undo** takes back a press that Yak has not started on.
- **Choices.** When Yak picks between real alternatives, the item shows what it picked, why, and the other options. One click switches.
- **Questions.** A question shows what Yak found, the options, the one it recommends, and the screenshots, diagrams or sample output that help to answer. Send each answer on its own. The others stay open, and the other fixes go on. An answer in your own words is sent as your message.
- **Teammates in the conversation.** A review shows in the conversation as one entry with the person's own words and up to three of the comments. A comment on the pull request has an entry too. So do a commit that fixed what somebody asked, and a press on **Ask to look again**.
- **Requests, questions and remarks.** Yak starts on a clear request by itself and replies with the commit that fixed it. For a question it writes an answer that waits until a person sends it. A remark, such as "Nice test!", needs nothing. When Yak is not sure, it asks you.
- **Replies as yourself.** A reply that you send from the thread goes out under your own GitHub name. Without a connected GitHub account the tab offers to connect one and keeps your text. Yak never posts your words under its own name instead. When GitHub refuses a reply, your text stays and you can try again or copy it. While a reply is on its way, Yak refuses another one to the same comment and says so.
- **Another look.** When everything a person asked for is fixed or answered, **Ask to look again** asks them on GitHub. Yak never asks by itself.
- **People from outside.** What somebody writes who may not start Yak is marked **From outside**. It reaches Claude only after a person who may start Yak presses **Let Yak fix it**, and then only the text they saw.
- **Who may press.** Anyone who can drive the thread. A guest thread shows it read-only. A main thread covers the pull requests of its sub-threads too.
- **Several threads.** When more than one thread holds the pull request, Yak fixes it in one of them. The others show the same status, read-only.
- **Public repositories.** Yak's own replies have a fixed text, such as "Fixed in 1a2b3c4.", so nothing from a private place can reach them.
- **Merge conflicts.** Yak resolves a conflict first, then goes on with the check.

Yak never fixes or replies on a pull request no thread holds. Its review page offers to start a thread that takes it over, with the request filled in.

## Linear Ticket Context

If a PR body or title references a Linear ticket identifier (e.g. `GEO-1234`), and the Yak instance has an active Linear OAuth connection, Yak fetches the ticket's title and description and injects them into the check prompt. A new rubric category, **Ticket Alignment**, becomes available; Claude flags cases where the PR drifts from what the ticket actually asked for.

No Linear connection? No identifier in the PR text? The check just skips this context silently.

## Sandbox Tests

The check runs in a sandbox cloned from the repository's template, so Claude can execute tests and type checkers against the changed files. The prompt explicitly encourages:

- Running test suites when a subset is identifiable from `CLAUDE.md`
- Running type checkers (`phpstan`, `tsc`) and linters (`pint`, `eslint`, `biome`) on changed files
- Promoting genuine failures to `must_fix` findings

Style-only issues that auto-formatters catch are suppressed: the prompt forbids them.

## Tuning The Prompt

The check prompt is editable under **Prompts**, slug `tasks-review` (it starts from `resources/views/prompts/tasks/review.blade.php`). The repository's **Agent instructions** are added to the instructions automatically.

## Dashboard

The **Yak's comments** page in Settings shows every finding Yak posted, with filters for severity, category, repository, scope, reviewer and comments with reactions, and groups by pull request, severity, category or repository. 👍 and 👎 reactions on GitHub are polled hourly and rolled up, so you can see which categories trend helpful and which are noisy.

- `/pr-reviews`: the main table.
- `/pr-reviews/for/{repoSlug}/{prNumber}`: every Yak check of one PR, with a **Re-run check** button.

Each run on the review page shows the findings panel: the model verdict, the counts of must-fix, should-fix and consider findings, the risk details when approval is on, the summary and each comment.

## Limitations

- Yak does not check pull requests from forks. It checks a pull request only when its branch lives in the repository itself and its author is a linked Yak user, has write access to the repository, or is a bot. To get checks, link your GitHub account under **Settings** or ask for write access.
- Checks are advisory unless the repository opts into risk-based approval. GitHub branch protection and CODEOWNERS requirements still apply; a Yak approval does not necessarily satisfy every required reviewer rule.
- Check accuracy scales with the prompt; expect some noise on `consider` findings. Use the 👎 reaction to signal false positives: the dashboard surfaces patterns.
- The `max_findings_per_review` cap (default 10) keeps checks focused. Tune via `config/yak.php` if needed.
- Incremental checks only compute the diff between the last SHA Yak checked and the current head. A full check is always available with **Re-run check**.

## Troubleshooting

- **Nothing was posted**: open the failed run from the **Yak's comments** page. The sandbox might have failed to check out the PR head, or Claude's output might be malformed. The run's **Full log** records both.
- **Posted but comments missing**: path filters may be too aggressive. Check the list under **Check path filters** and `review.exclude_paths` in `.yak/config.yml`.
- **Reactions not showing up**: the polling job runs hourly. Wait for the next cycle.
- **Linear ticket context not included**: confirm Yak is connected under **Settings > Linear** and the ticket identifier follows the `[A-Z]{2,6}-\d+` pattern.
