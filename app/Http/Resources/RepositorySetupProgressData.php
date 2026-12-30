<?php

namespace App\Http\Resources;

use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\TaskLog;

/**
 * One row per repository on the setup progress page.
 */
final class RepositorySetupProgressData
{
    /**
     * `state` is one of ready, running, waiting or failed.
     *
     * @param  array<int, string>  $slugs
     * @return array<int, array{slug: string, name: string, state: string, position: ?int, detail: string, prReviewEnabled: bool, repositoryUrl: string, setupUrl: ?string}>
     */
    public static function rows(array $slugs): array
    {
        $waiting = Repository::query()->where('setup_status', 'pending')
            ->whereDoesntHave('setupTask', fn ($query) => $query->whereIn('status', [TaskStatus::Running, TaskStatus::Cancelled, TaskStatus::Failed, TaskStatus::Expired]))
            ->orderBy('setup_task_id')->pluck('slug')->values()->all();

        return Repository::query()->with('setupTask')->whereIn('slug', $slugs)->orderBy('name')->get()
            ->map(function (Repository $repository) use ($waiting): array {
                $isRunning = $repository->setup_status === 'running' || $repository->setupTask?->status === TaskStatus::Running;
                $state = match (true) {
                    $isRunning => 'running',
                    $repository->setup_status === 'ready' => 'ready',
                    $repository->setup_status === 'failed', $repository->setupTask?->status === TaskStatus::Cancelled => 'failed',
                    default => 'waiting',
                };
                $position = $state === 'waiting' ? ((int) array_search($repository->slug, $waiting, true)) + 1 : null;
                $task = $repository->setupTask;

                return [
                    'slug' => $repository->slug,
                    'name' => $repository->name,
                    'state' => $state,
                    'position' => $position,
                    'detail' => self::detail($repository, $state, $position),
                    'prReviewEnabled' => (bool) $repository->pr_review_enabled,
                    'repositoryUrl' => route('repos.edit', $repository),
                    'setupUrl' => $task === null ? null : route('repos.runs.show', [$repository, $task]),
                ];
            })
            ->all();
    }

    private static function detail(Repository $repository, string $state, ?int $position): string
    {
        $review = $repository->pr_review_enabled ? 'Yak checks on' : 'Yak checks off';
        $task = $repository->setupTask;

        return match ($state) {
            'ready' => "Setup finished. {$review}.",
            'running' => ($task === null ? null : TaskLog::query()->where('yak_task_id', $task->id)->latest('id')->value('message')) ?? 'Setup is starting.',
            'failed' => $task?->status === TaskStatus::Cancelled ? 'Setup was cancelled.' : ($task !== null && $task->status === TaskStatus::Failed && filled($task->error_log) ? (string) $task->error_log : 'Setup did not finish.'),
            default => "Waiting for a free setup slot, number {$position} in line. {$review}.",
        };
    }
}
