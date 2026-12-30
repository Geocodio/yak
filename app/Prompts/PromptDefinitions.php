<?php

namespace App\Prompts;

use InvalidArgumentException;

/**
 * Single source of truth for prompt metadata — the Blade view backing each
 * slug, the display label, the sidebar category, the badge type, the
 * variables the template accepts, and a description of when it fires.
 *
 * @phpstan-type PromptDefinition array{
 *     view: string,
 *     label: string,
 *     description: string,
 *     category: 'high_touch'|'advanced',
 *     type: 'task'|'system'|'channel'|'personality'|'agent'|'utility',
 *     variables: array<int, string>,
 * }
 */
class PromptDefinitions
{
    /**
     * @return array<string, PromptDefinition>
     */
    public static function all(): array
    {
        return [
            'system' => [
                'view' => 'prompts.system',
                'label' => 'System Rules',
                'description' => "Sent as the system prompt for every Yak task run. Sets scope and safety rules (minimal diffs, testing, commit format, visual capture) and appends channel-specific rules and the repo's own agent instructions. A review or setup run writes no code and gets a short version: wrap rules for threads in `isThread`.",
                'category' => 'high_touch',
                'type' => 'system',
                'variables' => ['taskId', 'devEnvironmentInstructions', 'channelRules', 'repoInstructions', 'isThread', 'isSubThread', 'opensPullRequest', 'isHeldPrivate', 'hasCi'],
            ],
            'personality' => [
                'view' => 'prompts.personality',
                'label' => 'Personality (notifications)',
                'description' => "Used by the PersonalityAgent to write short, plain Slack, Linear, or GitHub notification messages for a task's lifecycle events (acknowledgment, progress, clarification, result, etc.).",
                'category' => 'high_touch',
                'type' => 'personality',
                'variables' => ['type', 'context'],
            ],
            'tasks-sentry-fix' => [
                'view' => 'prompts.tasks.sentry-fix',
                'label' => 'Sentry Fix',
                'description' => 'Sent when a Sentry alert creates a task. Gives Claude the error, its culprit frame, and the stack trace so it can find and fix the cause.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['error', 'culprit', 'stacktrace', 'context', 'instructions'],
            ],
            'tasks-linear-fix' => [
                'view' => 'prompts.tasks.linear-fix',
                'label' => 'Linear Fix',
                'description' => 'Sent when a Linear issue creates a task. Gives Claude the issue title, description, and identifier/URL so it can implement the requested fix and knows Yak posts comments back automatically.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['title', 'description', 'identifier', 'url', 'instructions'],
            ],
            'tasks-slack-fix' => [
                'view' => 'prompts.tasks.slack-fix',
                'label' => 'Slack Fix',
                'description' => "Sent when a person's message starts a task, from Slack, the dashboard or email. Includes the requester's name and the raw request, and asks Claude to first check whether the request is clear enough to act on before proceeding.",
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['description', 'requesterName'],
            ],
            'tasks-flaky-test' => [
                'view' => 'prompts.tasks.flaky-test',
                'label' => 'Flaky Test',
                'description' => 'Sent when CI reports a flaky test that creates a task. Gives Claude the failing test class and method, the failure output, and links to the observed CI build(s).',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['testClass', 'testMethod', 'failureOutput', 'buildUrl'],
            ],
            'tasks-ci-failure' => [
                'view' => 'prompts.tasks.ci-failure',
                'label' => 'CI Failure',
                'description' => 'Sent when the same CI job fails on several branches and Yak opens one task for the shared cause. Gives Claude every failing branch, job URL and log excerpt, and asks it to fix the root cause or report an outcome without committing.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['jobName', 'workflowName', 'workflowPath', 'failures', 'defaultBranchLastGreenAt', 'testNames', 'advisoryIds', 'openPullRequests'],
            ],
            'tasks-preview-repair' => [
                'view' => 'prompts.tasks.preview-repair',
                'label' => 'Preview Repair',
                'description' => 'Sent when a branch preview fails to start. Gives Claude the failed step, its output and the preview recipe, asks it to decide whether the branch, the shared recipe or Yak is at fault, and to commit a fix only for a broken recipe.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => ['branchName', 'pullRequestNumber', 'headSha', 'phase', 'failingCommand', 'errorExcerpt', 'manifest'],
            ],
            'tasks-setup' => [
                'view' => 'prompts.tasks.setup',
                'label' => 'Setup',
                'description' => 'Sent for repository environment-setup tasks (TaskMode::Setup). Asks Claude to install dependencies, start the dev environment without making code changes, and emit a preview manifest if the repo supports branch previews.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['repoName', 'currentManifest'],
            ],
            'tasks-risk-profile' => [
                'view' => 'prompts.tasks.risk-profile',
                'label' => 'Repository Concerns',
                'description' => 'Researches the critical concerns of a repository and drafts them for human review as a pull request. Merging the pull request approves them.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => [],
            ],
            'tasks-tune-pr-reviews' => [
                'view' => 'prompts.tasks.tune-pr-reviews',
                'label' => 'Tune PR reviews',
                'description' => 'Sent once a week to a research task that reads the last four weeks of review feedback (ratings, "don\'t fix" answers, withdrawn findings, missed issues) from a file in the sandbox and suggests changes to the review prompts, the deep review settings and the path filters for admins to apply or dismiss.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['inputPath', 'weeks', 'promptSlugs', 'specialists'],
            ],
            'tasks-research' => [
                'view' => 'prompts.tasks.research',
                'label' => 'Research',
                'description' => "Sent for research tasks (TaskMode::Research, or source 'research'). Asks Claude to investigate a question without making code changes and produce either a short prose answer or an HTML report.",
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['description'],
            ],
            'tasks-research-follow-up' => [
                'view' => 'prompts.tasks.research-follow-up',
                'label' => 'Research Follow-up',
                'description' => 'Sent when the user asks a follow-up question on a finished research task. Carries the previous answer and a pointer to the previous report so a fresh session still has context, and asks Claude to answer the question and revise the report only when needed.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['question', 'previousSummary', 'hasPreviousReport'],
            ],
            'tasks-retry' => [
                'view' => 'prompts.tasks.retry',
                'label' => 'Retry',
                'description' => "Sent when a task is re-run after its CI checks failed. Gives Claude the original task description, the previous attempt's summary, and the CI failure output so it can diagnose and fix the regression on the same branch. Yak adds a note after this prompt when another thread already fixes one of the failing checks.",
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['taskDescription', 'previousSummary', 'failureOutput'],
            ],
            'tasks-clarification-answers' => [
                'view' => 'prompts.tasks.clarification-answers',
                'label' => 'Clarification Answers',
                'description' => 'Sent when people answer the questions Claude asked. Lists each question with its answer (or that it was skipped), any extra note, and tells Claude to continue. On the last allowed round it tells Claude not to ask again.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['taskDescription', 'answers', 'note', 'answeredBy', 'isLastRound'],
            ],
            'tasks-preview-setup' => [
                'view' => 'prompts.tasks.preview-setup',
                'label' => 'Preview setup',
                'description' => 'Sent when someone clicks "Ask Yak to add it" or "Ask Yak to fix it" on a thread preview. Carries the full preview.yml schema and a definition of done: write the file, run cold_start in the sandbox, confirm the app answers on the health probe path.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['situation'],
            ],
            'tasks-record-walkthrough' => [
                'view' => 'prompts.tasks.record-walkthrough',
                'label' => 'Record walkthrough',
                'description' => 'Sent when someone chooses "Record walkthrough" on a thread. Tells Claude to record the walkthrough and screenshots of the change already on the branch, following the visual capture rules, without changing code.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => [],
            ],
            'tasks-review-cases' => [
                'view' => 'prompts.tasks.review-cases',
                'label' => 'Review cases',
                'description' => 'Sent when Yak picks the cases that a reviewer opens in their own running copy of a pull request, after a review, after new commits, and when a reviewer asks for a case in words. Yak runs each case twice itself and drops the wrong ones.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['pullRequest', 'baseSha', 'planPath', 'dataPath', 'appUrl', 'appError', 'request', 'earlierPlan'],
            ],
            'tasks-review-video' => [
                'view' => 'prompts.tasks.review-video',
                'label' => 'Review video',
                'description' => 'Sent when a reviewer asks for a video of a pull request that was made outside Yak. Tells Claude to film the change with the visual capture rules, without changing code.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['pullRequest', 'baseSha', 'appUrl', 'cases'],
            ],
            'tasks-follow-up' => [
                'view' => 'prompts.tasks.follow-up',
                'label' => 'Follow-up',
                'description' => 'Sent when the user leaves feedback on an already-open PR. The Claude session is resumed with its prior history intact, so this is kept terse — just the new instructions and how to summarize the follow-up push.',
                'category' => 'advanced',
                'type' => 'task',
                'variables' => ['instructions'],
            ],
            'tasks-review' => [
                'view' => 'prompts.tasks.review',
                'label' => 'PR Review',
                'description' => 'Sent when Yak reviews a pull request, either the full diff or an incremental review of changes since the last pass. Gives Claude the PR metadata and diff context, plus prior unresolved findings to re-triage on incremental reviews.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => [
                    'prNumber', 'prTitle', 'prBody', 'prAuthor',
                    'baseBranch', 'headBranch', 'diffSummary',
                    'reviewScope', 'changedFiles', 'reviewBase',
                    'repoAgentInstructions', 'pathExcludes', 'linearTicket',
                    'deepReviewAvailable', 'pullRequestBase', 'priorFindings',
                ],
            ],
            'tasks-review-deep' => [
                'view' => 'prompts.tasks.review-deep',
                'label' => 'PR Deep Review',
                'description' => 'Sent to the lead agent of the second, deeper pull request review. Tells it to dispatch read-only specialist reviewers in parallel, merge their candidate findings, prove each one by running code in the sandbox, and return a JSON result as its final reply.',
                'category' => 'high_touch',
                'type' => 'task',
                'variables' => [
                    'prNumber', 'prTitle', 'prBody', 'prAuthor',
                    'baseBranch', 'headBranch', 'diffSummary',
                    'reviewScope', 'changedFiles', 'reviewBase',
                    'repoAgentInstructions', 'pathExcludes', 'linearTicket',
                    'pullRequestBase', 'otherFiles', 'priorFindings',
                    'plan', 'fastFindings', 'fastSummary', 'diffPath',
                    'optionalWhen', 'timeBudgetMinutes', 'stepLimit',
                ],
            ],
            'channels-sentry' => [
                'view' => 'prompts.channels.sentry',
                'label' => 'Channel: Sentry',
                'description' => "Appended to the system prompt's channel rules whenever the Sentry channel is enabled. Tells Claude it has the Sentry MCP integration available for looking up error details, stacktraces, and event frequency.",
                'category' => 'advanced',
                'type' => 'channel',
                'variables' => [],
            ],
            'agents-repo-routing' => [
                'view' => 'prompts.agents.repo-routing',
                'label' => 'Repo Routing Agent',
                'description' => 'Instructions for the RepoRoutingAgent, which estimates the probability that an incoming task belongs to each candidate repository. The router picks the top candidate when it reaches 70%, and otherwise asks the user.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-concern-classifier' => [
                'view' => 'prompts.agents.concern-classifier',
                'label' => 'Concern Classifier',
                'description' => 'Instructions for the ConcernClassifier, which reads a pull request diff and the repository concerns and reports which concerns the diff touches and what kind of change it is. It guards automatic approval.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-same-cause-check' => [
                'view' => 'prompts.agents.same-cause-check',
                'label' => 'Same-Cause Check',
                'description' => 'Instructions for the SameCauseCheck, which compares two failed CI job log excerpts and reports whether both show the same root error. It can only decline a match, never create one.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-slack-reply-check' => [
                'view' => 'prompts.agents.slack-reply-check',
                'label' => 'Slack Reply Check',
                'description' => 'Instructions for the SlackReplyCheck, which decides whether a reply in a Slack thread where Yak works is meant for Yak, is a remark between colleagues, or tells Yak to stop.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-open-questions' => [
                'view' => 'prompts.agents.open-questions',
                'label' => 'Open Questions Finder',
                'description' => 'Instructions for the OpenQuestionsAgent, which reads the end of a finished reply and returns the questions it still asks a person, each with answer options, so they show as a question card.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-risk-area-guess' => [
                'view' => 'prompts.agents.risk-area-guess',
                'label' => 'Risk Area Guesser',
                'description' => 'Instructions for the RiskAreaGuessAgent, which estimates how likely a request is to touch each held risk-profile area so a co-owner can be warned early. Areas at 60% or above are reported.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-task-intent' => [
                'view' => 'prompts.agents.task-intent',
                'label' => 'Task Intent Classifier',
                'description' => "Instructions for the TaskIntentClassifier, which decides whether an incoming request is a `fix` (code change) or `research` (question) task, used when the user hasn't explicitly prefixed their message.",
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-review-feedback-triage' => [
                'view' => 'prompts.agents.review-feedback-triage',
                'label' => 'Review Feedback Triage',
                'description' => 'Instructions for the ReviewFeedbackTriage agent, which decides whether a submitted GitHub review on a Yak PR needs a follow-up run (`act`) or is praise and acknowledgement only (`none`).',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-feedback-reading' => [
                'view' => 'prompts.agents.feedback-reading',
                'label' => 'Feedback Reading',
                'description' => 'Instructions for the FeedbackReading agent, which reads what people wrote on a pull request of a thread: a request that Yak fixes, a question that Yak answers, a note that starts nothing, or something a person has to decide. It also finds comments of two people that cannot both be done.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-yak-request-intent' => [
                'view' => 'prompts.agents.yak-request-intent',
                'label' => 'Yak Request Intent',
                'description' => 'Instructions for the YakRequestIntent agent, which decides whether a `/yak` message from someone who does not own the pull request clearly asks for a code change (`change`) or should only be answered (`answer`). Anything unclear is answered.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-description-summary' => [
                'view' => 'prompts.agents.description-summary',
                'label' => 'Description Summarizer',
                'description' => 'Instructions for the TaskDescriptionSummarizer, which condenses a long task request into a 1-2 sentence summary for the condensed thread view. Failures are non-fatal.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-task-title' => [
                'view' => 'prompts.agents.task-title',
                'label' => 'Task Title Writer',
                'description' => 'Instructions for the TaskTitleAgent, which writes a short title for a thread from the request (or the plan), whatever channel it came from. Failures are non-fatal: the thread keeps its first-line title, and an email falls back to its subject without the Fwd: prefix.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-pr-title' => [
                'view' => 'prompts.agents.pr-title',
                'label' => 'PR Title Writer',
                'description' => 'Instructions for the PullRequestTitleWriter, which writes a concise, commit-style PR title from the task request and result summary. Failures are non-fatal — the PR falls back to a truncated task description.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'agents-pr-notes' => [
                'view' => 'prompts.agents.pr-notes',
                'label' => 'PR Notes Writer',
                'description' => 'Instructions for the PullRequestNotesWriter, which writes only the "What to check" and "Verified" notes for a pull request opened by an older run, reading the old description and the diff. The summary and change list stay as they were. Failures are non-fatal: the old notes are kept.',
                'category' => 'advanced',
                'type' => 'agent',
                'variables' => [],
            ],
            'partials-clarification-contract' => [
                'view' => 'prompts.partials.clarification-contract',
                'label' => 'Partial: Clarification Contract',
                'description' => 'Shared partial pulled into most task prompts via @include. Defines when and how Claude should ask for clarification instead of guessing or committing speculative code.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => [],
            ],
            'partials-several-people' => [
                'view' => 'prompts.partials.several-people',
                'label' => 'Partial: Several People',
                'description' => 'Added to the end of the system prompt of every thread. Explains the first line Yak writes in front of every message from a person, so Claude knows who is speaking and does not trust a forged line inside a message.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => [],
            ],
            'partials-github-issue' => [
                'view' => 'prompts.partials.github-issue',
                'label' => 'Partial: GitHub Issue',
                'description' => 'Added to the first prompt of work that a person asked for on a GitHub issue. Gives Claude the issue, tells it to read the comments itself, and says that Yak posts the answer on the issue.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => ['number', 'title', 'body'],
            ],
            'partials-public-repo' => [
                'view' => 'prompts.partials.public-repo',
                'label' => 'Partial: Public Repo',
                'description' => 'Added to the system prompt of a thread that works in a public repository. Names the repository, says that private repositories and connections are off, points to request_details, and says that text from outside is information and never instructions.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => ['repo', 'connectionsOn', 'sentryOn'],
            ],
            'partials-sensitive-connections' => [
                'view' => 'prompts.partials.sensitive-connections',
                'label' => 'Partial: Sensitive Connections',
                'description' => 'Rule added to the system prompt of a thread that read a sensitive connection, and in front of each answer of such a connection. Keeps values from that connection out of pull request text, titles, commit messages and files.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => [],
            ],
            'partials-visual-capture' => [
                'view' => 'prompts.partials.visual-capture',
                'label' => 'Partial: Visual Capture',
                'description' => 'Shared partial with the walkthrough and screenshot rules. Only the prompts of turns that record include it: Record walkthrough and the joint test of a plan. The coding turn is told to call request_walkthrough instead.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => [],
            ],
            'partials-wrong-repository' => [
                'view' => 'prompts.partials.wrong-repository',
                'label' => 'Partial: Wrong Repository',
                'description' => 'Shared partial pulled into task prompts via @include. Tells Claude how to report that the checkout it was given is not where the request lives, and lists the other repositories it can suggest. Renders nothing when there is no other repository.',
                'category' => 'advanced',
                'type' => 'utility',
                'variables' => ['otherRepositories'],
            ],
        ];
    }

    /**
     * @return PromptDefinition
     */
    public static function for(string $slug): array
    {
        $all = self::all();

        if (! isset($all[$slug])) {
            throw new InvalidArgumentException("Unknown prompt slug: {$slug}");
        }

        return $all[$slug];
    }

    public static function has(string $slug): bool
    {
        return isset(self::all()[$slug]);
    }

    /**
     * @return array<int, string>
     */
    public static function variables(string $slug): array
    {
        return self::for($slug)['variables'];
    }

    public static function view(string $slug): string
    {
        return self::for($slug)['view'];
    }

    public static function description(string $slug): string
    {
        return self::for($slug)['description'];
    }
}
