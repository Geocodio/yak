<?php

namespace App\Channels\GitHub;

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Models\YakTask;
use App\Services\WorkSummaryParser;
use Illuminate\Support\Str;

/**
 * What Yak writes on a GitHub issue about work that was asked for there: its questions, its answer or pull request, and
 * why it stopped. An issue has many readers, so progress stays out of it.
 */
class IssueComment
{
    /** GitHub refuses a comment of more than 65,536 characters; the rest is for the links under it. */
    private const int MAXIMUM_LENGTH = 60_000;

    /** The text for the issue, or null when the notification is not for its readers. */
    public static function for(YakTask $task, NotificationType $type, string $message): ?string
    {
        $text = match ($type) {
            NotificationType::Result => self::result($task) ?? $message,
            NotificationType::Clarification, NotificationType::Reminder, NotificationType::Cancelled, NotificationType::Expiry => $message,
            // A walkthrough that could not be recorded after the work succeeded is about the pull request.
            NotificationType::Error => $task->status === TaskStatus::Success ? null : $message,
            default => null,
        };

        return $text === null ? null : Str::limit($text, self::MAXIMUM_LENGTH);
    }

    /** The agent's own words instead of the short notification, so a question on the issue gets its whole answer there. */
    private static function result(YakTask $task): ?string
    {
        $summary = trim((string) $task->result_summary);

        if ($task->pr_number === null || $task->pr_url === null) {
            return $summary === '' ? null : $summary;
        }

        $isFollowUp = $task->parent_task_id !== null;
        // The summary of new work is the body of the pull request; its first paragraph says what changed.
        $words = $isFollowUp ? $summary : Str::before(WorkSummaryParser::parse($summary)['summary'], "\n\n");
        $pullRequest = match (true) {
            ! $isFollowUp => "Pull request: #{$task->pr_number}. Merging it closes this issue.",
            $task->pushed_nothing => null,
            default => "I pushed this to #{$task->pr_number}.",
        };

        return implode("\n\n", array_filter([$words, $pullRequest, 'Comment `/yak` here to ask for a change.']));
    }
}
