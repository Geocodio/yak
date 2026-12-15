<?php

namespace App\Enums;

/**
 * The work Yak starts by itself on every install. Each value is the `source` of the tasks that the job creates.
 */
enum BuiltInAutomation: string
{
    case CiFailures = 'ci-failure';
    case FlakyTests = 'flaky-test';
    case SentryIssues = 'sentry';
    case PreviewRepairs = 'preview-repair';

    public function label(): string
    {
        return match ($this) {
            self::CiFailures => 'Fix CI failures',
            self::FlakyTests => 'Fix flaky tests',
            self::SentryIssues => 'Fix new Sentry issues',
            self::PreviewRepairs => 'Repair broken previews',
        };
    }

    public function trigger(): AutomationTrigger
    {
        return $this === self::FlakyTests ? AutomationTrigger::Time : AutomationTrigger::Call;
    }

    public function triggerText(): string
    {
        return match ($this) {
            self::CiFailures => 'When the default branch fails, or several branches fail for one cause',
            self::FlakyTests => 'Every 2 hours, from the CI logs',
            self::SentryIssues => 'When a Sentry issue in a linked project passes the threshold',
            self::PreviewRepairs => 'When a preview does not start',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CiFailures => 'Finds the cause of a failed CI job and opens a PR with the fix. A failure that only one branch has stays with the author of that branch.',
            self::FlakyTests => 'Finds tests that failed on the default branch in the last two days and opens a PR with the fix.',
            self::SentryIssues => 'Finds the cause of a Sentry issue and opens a PR with the fix: new issues as their alert fires, and existing ones within the daily limit. It skips errors that code cannot fix, such as a short network problem.',
            self::PreviewRepairs => 'Finds out why a preview failed. It opens a PR only when the shared preview setup of the repository is broken.',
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
        };
    }
}
