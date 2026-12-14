<?php

namespace App\Http\Resources;

use App\Models\Observation;
use App\Models\YakTask;
use App\Support\ObservationKind;
use App\Support\ObservationSource;
use App\Support\ObservationStory;
use App\Support\TaskPageUrl;

/**
 * Flattens an {@see Observation} into the shape the Observations page
 * renders. The array shape below is the source of truth for
 * `resources/js/types/observations.ts`.
 */
final class ObservationData
{
    /**
     * @param  array<int, YakTask>  $tasks  the tasks the viewer may see, by id
     * @param  array<int, ?string>  $taskUrls  task id to page url, from {@see TaskPageUrl::forVisibleTaskIds()}
     * @param  array<int, string>  $previewBranches  from {@see ObservationStory::previewBranches()}
     * @return array{
     *     id: int,
     *     repo: ?string,
     *     source: string,
     *     sourceLabel: string,
     *     kind: string,
     *     kindLabel: string,
     *     outcome: string,
     *     summary: string,
     *     subject: ?string,
     *     referenceUrl: ?string,
     *     createdAgo: string,
     *     createdAt: string,
     *     createdTooltip: string,
     *     sourceGroup: string,
     *     taskId: ?int,
     *     title: string,
     *     reason: string,
     *     why: string,
     *     checks: list<array{label: string, state: string}>,
     *     facts: list<array{label: string, values: list<string>, isCode: bool, url: ?string}>,
     *     error: ?string,
     *     thread: ?array{url: ?string, state: string, pullRequest: ?array{number: ?int, url: string}, finding: ?string, openedAt: ?string, pullRequestOpenedAt: ?string, mergedAt: ?string, finishedAt: ?string},
     * }
     */
    public static function from(Observation $observation, array $tasks = [], array $taskUrls = [], array $previewBranches = []): array
    {
        $kind = ObservationKind::of($observation);
        $story = new ObservationStory($observation, $previewBranches);
        $task = $observation->yak_task_id === null ? null : ($tasks[$observation->yak_task_id] ?? null);
        $thread = $task === null ? null : ObservationThreadData::from($task, $taskUrls[$task->id] ?? null);

        return [
            ...self::common($observation),
            // Yak files a request under this stand-in until somebody picks its repository.
            'repo' => $observation->repo === 'unknown' ? null : $observation->repo,
            'sourceGroup' => ObservationSource::group($observation->source),
            'taskId' => $task?->id,
            'title' => $story->title(),
            'reason' => $kind->reason(),
            'why' => self::why($observation, $kind, $task, $thread['finding'] ?? null),
            'checks' => $kind->checks,
            'facts' => $story->facts(),
            'error' => $story->error(),
            'thread' => $thread,
        ];
    }

    /**
     * Why Yak decided this, or what it found where it opened a thread.
     */
    private static function why(Observation $observation, ObservationKind $kind, ?YakTask $task, ?string $finding): string
    {
        $metadata = $observation->metadata ?? [];

        return match (true) {
            $observation->outcome === Observation::OUTCOME_ACTED => $finding ?? $kind->why,
            $observation->kind === 'flaky_test.existing_pr' && isset($metadata['pr_number'], $metadata['match_reason']) => "Pull request #{$metadata['pr_number']} " . (($metadata['pr_merged'] ?? false) ? 'has merged' : 'is open') . " and {$metadata['match_reason']}.",
            $task?->pr_merged_at !== null && $task->pr_merged_at->lte($observation->created_at) => 'The fix in #' . $task->pullRequestNumber() . ' had merged. This failure can come from code without it.',
            default => $kind->why === '' ? $observation->summary : $kind->why,
        };
    }

    /**
     * The fields both the web and the app show, without any task link.
     *
     * @return array{
     *     id: int,
     *     repo: ?string,
     *     source: string,
     *     sourceLabel: string,
     *     kind: string,
     *     kindLabel: string,
     *     outcome: string,
     *     summary: string,
     *     subject: ?string,
     *     referenceUrl: ?string,
     *     createdAgo: string,
     *     createdAt: string,
     *     createdTooltip: string,
     * }
     */
    public static function common(Observation $observation): array
    {
        return [
            'id' => $observation->id,
            'repo' => $observation->repo,
            'source' => $observation->source,
            'sourceLabel' => ObservationSource::label($observation->source),
            'kind' => $observation->kind,
            'kindLabel' => ObservationKind::of($observation)->label,
            'outcome' => $observation->outcome,
            'summary' => $observation->summary,
            'subject' => $observation->subject,
            'referenceUrl' => $observation->reference_url,
            'createdAgo' => $observation->created_at->diffForHumans(short: true),
            'createdAt' => $observation->created_at->toIso8601String(),
            'createdTooltip' => $observation->created_at->toDayDateTimeString(),
        ];
    }
}
