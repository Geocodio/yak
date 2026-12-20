<?php

namespace App\Enums;

/**
 * The work Yak starts by itself on every install. Each value is the `source` of the tasks that the job creates.
 */
enum BuiltInAutomation: string
{
    /** CI failures that may be worked on at once in a repository, until the guardrail of the automation says otherwise. */
    public const int CI_FAILURES_IN_FLIGHT = 3;

    /** Preview investigations a repository may start a day, until the guardrail of the automation says otherwise. */
    public const int PREVIEW_INVESTIGATIONS_PER_DAY = 3;

    case CiFailures = 'ci-failure';
    case FlakyTests = 'flaky-test';
    case SentryIssues = 'sentry';
    case PreviewRepairs = 'preview-repair';
    case TunePrReviews = 'tune-pr-reviews';

    public function label(): string
    {
        return match ($this) {
            self::CiFailures => 'Fix CI failures',
            self::FlakyTests => 'Fix flaky tests',
            self::SentryIssues => 'Fix new Sentry issues',
            self::PreviewRepairs => 'Repair broken previews',
            self::TunePrReviews => 'Tune PR reviews',
        };
    }

    public function trigger(): AutomationTrigger
    {
        return in_array($this, [self::FlakyTests, self::TunePrReviews], true) ? AutomationTrigger::Time : AutomationTrigger::Call;
    }

    public function triggerText(): string
    {
        return match ($this) {
            self::CiFailures => 'When the default branch fails, or several branches fail for one cause',
            self::FlakyTests => 'Every 2 hours, from the CI logs',
            self::SentryIssues => 'When a Sentry issue in a linked project passes the threshold',
            self::PreviewRepairs => 'When a preview does not start',
            self::TunePrReviews => 'Mondays at 8:00 AM, from the last four weeks of reviews',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CiFailures => 'Finds the cause of a failed CI job and opens a PR with the fix. A failure that only one branch has stays with the author of that branch.',
            self::FlakyTests => 'Finds tests that failed on the default branch in the last two days and opens a PR with the fix.',
            self::SentryIssues => 'Finds the cause of a Sentry issue and opens a PR with the fix: new issues as their alert fires, and existing ones within the daily limit. It skips errors that code cannot fix, such as a short network problem.',
            self::PreviewRepairs => 'Finds out why a preview failed. It opens a PR only when the shared preview setup of the repository is broken.',
            self::TunePrReviews => 'Reads the last four weeks of ratings, won\'t-fix answers, withdrawn findings and the issues teammates raised that a review missed, and suggests changes to the review prompts, the deep review settings and the path filters. An admin applies or dismisses each suggestion; nothing changes by itself.',
        };
    }

    /**
     * What the job does without asking anybody.
     *
     * @return list<string>
     */
    public function may(): array
    {
        return match ($this) {
            self::CiFailures => ['Read the code and the CI logs', 'Open one PR for each cause', 'Message the person responsible for the repository when the PR is ready or there is no fix'],
            self::FlakyTests => ['Read the code and the CI logs', 'Open one PR for the tests that failed on one commit', 'Message the person responsible for the repository when the PR is ready'],
            self::SentryIssues => ['Read the code and the Sentry issue', 'Open one PR for each issue', 'Message the person responsible for the repository when the PR is ready'],
            self::PreviewRepairs => ['Read the code and the output of the preview', 'Open one PR for each cause, at most 3 investigations a day in a repository', 'Tell the author of the PR whose preview failed'],
            self::TunePrReviews => ['Read the code and a file of the last four weeks of review feedback', 'Write suggestions for the admins to apply or dismiss', 'Tell the admins once a week when there are new suggestions'],
        };
    }

    /**
     * What Yak's version of the job tells the agent, in the words the card shows. A team adds its own words to it;
     * the engine keeps writing the rest of the prompt.
     */
    public function defaultPrompt(): string
    {
        return match ($this) {
            self::CiFailures => 'A CI job fails on the default branch, or several branches fail for one cause. Find the cause from the CI logs and the code, and open one PR with the fix. A failure that only one branch has stays with the author of that branch.',
            self::FlakyTests => 'Tests failed on the default branch in the last two days. Tests that failed at one commit usually share one root cause, so investigate them together, fix the cause and open one PR.',
            self::SentryIssues => 'A Sentry issue passed the threshold. Find the root cause from the stack trace and the code, and open one PR with the fix. Skip errors that code cannot fix, such as a short network problem.',
            self::PreviewRepairs => 'A preview did not start. Find out why from the output of the preview. Open a PR only when the shared preview setup of the repository is broken.',
            self::TunePrReviews => 'Read the last four weeks of ratings, won\'t-fix answers, withdrawn findings and the issues that a review missed. Suggest changes to the review prompts, the deep review settings and the path filters, with the evidence for each.',
        };
    }

    /**
     * The code steps of Yak's version of the job, by the names in the step library.
     *
     * @return list<array{step: string, settings: array<string, mixed>}>
     */
    public function defaultSteps(): array
    {
        return [['step' => match ($this) {
            self::CiFailures => 'ci_failures',
            self::FlakyTests => 'flaky_tests',
            self::SentryIssues => 'sentry_issues',
            self::PreviewRepairs => 'preview_failed',
            self::TunePrReviews => 'review_feedback',
        }, 'settings' => []]];
    }

    /**
     * The caps of Yak's version of the job, as guardrail values. Sentry has no value of its own: its daily limit
     * is the `runs_per_day` of the row or of a repository when set, otherwise the limit in the Sentry settings
     * (`SentryPolicy`), which a team may have saved already.
     *
     * @return array<string, int>
     */
    public function defaultGuardrails(): array
    {
        return match ($this) {
            self::CiFailures => ['open_at_once' => self::CI_FAILURES_IN_FLIGHT],
            self::PreviewRepairs => ['runs_per_day' => self::PREVIEW_INVESTIGATIONS_PER_DAY],
            default => [],
        };
    }

    /**
     * Every built-in job starts threads by itself; `threads` is an outcome kind of `config/automations.php`.
     *
     * @return array<string, string>
     */
    public function defaultOutcomes(): array
    {
        return ['threads' => 'by_itself'];
    }
}
