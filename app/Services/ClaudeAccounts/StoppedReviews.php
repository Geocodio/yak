<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\TaskRun;
use App\Models\YakTask;

/**
 * The pull requests whose last review stopped because its Claude account was at a limit or needed a new secret.
 *
 * @phpstan-type StoppedReview array{repo: string, number: int}
 */
final class StoppedReviews
{
    /** The weekly limit is the longest one, and a review that stopped before it no longer matters. */
    private const int DAYS = 8;

    /** Why a run says its account stopped it. */
    public const array REASONS = ['usage_limit', 'auth_failed'];

    /**
     * @return list<StoppedReview>
     */
    public function on(ClaudeAccount $account): array
    {
        // A task can run its review again, so only its last run says whether it is stopped.
        $lastRuns = TaskRun::query()
            ->whereIn('kind', [TaskRunKind::Review, TaskRunKind::ReviewDeep])
            ->where('started_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('yak_task_id')
            ->selectRaw('max(id)');
        $taskIds = TaskRun::query()
            ->whereIn('id', $lastRuns)
            ->where('claude_account_id', $account->id)
            ->whereIn('error_subtype', self::REASONS)
            ->pluck('yak_task_id');

        $tasks = YakTask::query()->withoutGlobalScopes()->whereIn('id', $taskIds)->orderBy('id')->get()->keyBy('external_id');

        if ($tasks->isEmpty()) {
            return [];
        }

        $newest = YakTask::query()->withoutGlobalScopes()
            ->where('mode', TaskMode::Review)
            ->whereIn('external_id', $tasks->keys())
            ->groupBy('external_id')
            ->selectRaw('external_id, max(id) as newest_id')
            ->pluck('newest_id', 'external_id');
        $closed = PrReview::query()
            ->whereIn('pr_url', $tasks->keys())
            ->where(fn ($query) => $query->whereNotNull('pr_merged_at')->orWhereNotNull('pr_closed_at'))
            ->pluck('pr_url');

        return array_values($tasks
            ->filter(fn (YakTask $task, string $url): bool => (int) $newest->get($url) === $task->id && $task->pr_merged_at === null && $task->pr_closed_at === null && ! $closed->contains($url))
            ->map(fn (YakTask $task): array => [
                'repo' => (string) $task->repo,
                'number' => (int) ((json_decode((string) $task->context, true) ?: [])['pr_number'] ?? 0),
            ])
            ->filter(fn (array $review): bool => $review['number'] > 0)
            ->all());
    }
}
