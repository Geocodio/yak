<?php

namespace App\Http\Resources;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;

/**
 * The PR reviews that are queued or running, for the in-progress strip on the PR reviews page.
 *
 * @phpstan-type Row array{id: string, status: 'queued'|'running', prNumber: int, title: string, repoSlug: string, startedAt: ?string, createdAt: string, url: string}
 */
final class PrReviewInProgressData
{
    private const int LIMIT = 20;

    /**
     * Running reviews first, then queued ones, the oldest first in each group.
     *
     * @param  list<string>  $repos
     * @return list<Row>
     */
    public static function list(array $repos = []): array
    {
        $rows = [];

        $tasks = YakTask::query()
            ->where('mode', TaskMode::Review)
            ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying])
            ->when($repos !== [], fn (Builder $query) => $query->whereIn('repo', $repos))
            ->orderByRaw('case when status = ? then 1 else 0 end', [TaskStatus::Pending->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        foreach ($tasks as $task) {
            $prNumber = $task->pullRequestNumber();

            if ($prNumber === null) {
                continue;
            }

            $rows[] = [
                'id' => $task->public_id,
                'status' => $task->status === TaskStatus::Pending ? 'queued' : 'running',
                'prNumber' => $prNumber,
                'title' => self::title($task),
                'repoSlug' => $task->repo,
                'startedAt' => $task->started_at?->toIso8601String(),
                'createdAt' => ($task->created_at ?? now())->toIso8601String(),
                'url' => route('pr-reviews.for-pr', [$task->repo, $prNumber]),
            ];
        }

        return $rows;
    }

    /**
     * The PR title from the task context, or the task description when the context carries none.
     */
    public static function title(YakTask $task): string
    {
        $title = trim((string) (self::context($task)['title'] ?? ''));

        return $title !== '' ? $title : (string) $task->description;
    }

    /**
     * @return array<string, mixed>
     */
    public static function context(YakTask $task): array
    {
        $context = json_decode((string) $task->context, true);

        return is_array($context) ? $context : [];
    }
}
