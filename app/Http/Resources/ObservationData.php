<?php

namespace App\Http\Resources;

use App\Models\Observation;
use App\Support\TaskPageUrl;

/**
 * Flattens an {@see Observation} into the shape the Observations page
 * renders. The array shape below is the source of truth for
 * `resources/js/types/observations.ts`.
 */
final class ObservationData
{
    /**
     * @param  array<int, ?string>  $taskUrls  task id to page url, from {@see TaskPageUrl::forVisibleTaskIds()}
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
     *     taskId: ?int,
     *     taskUrl: ?string,
     *     createdAgo: string,
     *     createdAt: string,
     *     createdTooltip: string,
     * }
     */
    public static function from(Observation $observation, array $taskUrls = []): array
    {
        return [
            ...self::common($observation),
            'taskId' => $observation->yak_task_id,
            'taskUrl' => $observation->yak_task_id === null ? null : ($taskUrls[$observation->yak_task_id] ?? null),
        ];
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
            'sourceLabel' => match ($observation->source) {
                'flaky-test', 'ci-failure' => 'CI',
                'sentry' => 'Sentry',
                default => $observation->source,
            },
            'kind' => $observation->kind,
            'kindLabel' => self::label($observation->kind),
            'outcome' => $observation->outcome,
            'summary' => $observation->summary,
            'subject' => $observation->subject,
            'referenceUrl' => $observation->reference_url,
            'createdAgo' => $observation->created_at->diffForHumans(short: true),
            'createdAt' => $observation->created_at->toIso8601String(),
            'createdTooltip' => $observation->created_at->toDayDateTimeString(),
        ];
    }

    /**
     * Human labels for the machine kinds. An unknown kind falls back to its
     * own key rather than disappearing, so a new kind is visible on the page
     * before anyone gets round to naming it.
     */
    private static function label(string $kind): string
    {
        return match ($kind) {
            'flaky_test.task_created' => 'Task opened',
            'flaky_test.below_threshold' => 'Below threshold',
            'flaky_test.already_claimed' => 'Already handled',
            'flaky_test.existing_pr' => 'PR already out',
            'flaky_test.no_commit' => 'No commit',
            'sentry.task_created' => 'Task opened',
            'sentry.duplicate' => 'Already handled',
            'sentry.csp_violation' => 'CSP violation',
            'sentry.transient_error' => 'Transient error',
            'sentry.unknown_project' => 'Unmapped project',
            'sentry.missing_tag' => 'Missing tag',
            'flaky_test.turned_off', 'ci_failure.turned_off', 'sentry.turned_off', 'preview_repair.turned_off' => 'Turned off',
            default => $kind,
        };
    }
}
