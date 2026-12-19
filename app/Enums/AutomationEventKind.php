<?php

namespace App\Enums;

/**
 * The named events an automation can wait for.
 */
enum AutomationEventKind: string
{
    case PullRequestMerged = 'pull_request.merged';
    case PullRequestClosedUnmerged = 'pull_request.closed_unmerged';
    case PullRequestOpened = 'pull_request.opened';
    case PullRequestChangesRequested = 'pull_request.changes_requested';
    case PullRequestReviewSubmitted = 'pull_request.review_submitted';
    case PushDefaultBranch = 'push.default_branch';
    case CiFailedDefaultBranch = 'ci.failed_default_branch';
    case CiRecoveredDefaultBranch = 'ci.recovered_default_branch';
    case IssueOpened = 'issue.opened';
    case IssueLabeled = 'issue.labeled';
    case ReleasePublished = 'release.published';
    case SentryAlert = 'sentry.alert';
    case SentryResolved = 'sentry.resolved';
    case SentryRegressed = 'sentry.regressed';
    case PreviewFailed = 'preview.failed';
    case ThreadOpened = 'thread.opened';
    case ThreadClosed = 'thread.closed';
    case ThreadFailed = 'thread.failed';
    case AutomationResult = 'automation.result';
    case LinearIssueCreated = 'linear.issue_created';
    case LinearIssueStateChanged = 'linear.issue_state_changed';

    public function label(): string
    {
        return match ($this) {
            self::PullRequestMerged => 'A pull request was merged',
            self::PullRequestClosedUnmerged => 'A pull request was closed without merging',
            self::PullRequestOpened => 'A pull request was opened',
            self::PullRequestChangesRequested => 'Changes were requested on a pull request',
            self::PullRequestReviewSubmitted => 'A review was submitted',
            self::PushDefaultBranch => 'Code was pushed to the default branch',
            self::CiFailedDefaultBranch => 'CI failed on the default branch',
            self::CiRecoveredDefaultBranch => 'CI recovered on the default branch',
            self::IssueOpened => 'An issue was opened',
            self::IssueLabeled => 'An issue was labeled',
            self::ReleasePublished => 'A release was published',
            self::SentryAlert => 'Sentry sent an alert',
            self::SentryResolved => 'A Sentry issue was resolved',
            self::SentryRegressed => 'A Sentry issue came back',
            self::PreviewFailed => 'A preview failed',
            self::ThreadOpened => 'A thread was opened',
            self::ThreadClosed => 'A thread was closed',
            self::ThreadFailed => 'A thread failed',
            self::AutomationResult => 'An automation had a result',
            self::LinearIssueCreated => 'A Linear issue was created',
            self::LinearIssueStateChanged => 'A Linear issue changed state',
        };
    }
}
