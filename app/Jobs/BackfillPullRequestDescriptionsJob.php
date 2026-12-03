<?php

namespace App\Jobs;

use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queues one backfill job per open pull request Yak opened, each 30 seconds after the previous one,
 * so GitHub, the model and the image renderer are never hit in a burst.
 */
class BackfillPullRequestDescriptionsJob implements ShouldQueue
{
    use Queueable;

    public const int SECONDS_BETWEEN_JOBS = 30;

    public function __construct(public readonly ?string $repoSlug = null)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        foreach (self::openPullRequests($this->repoSlug) as $index => $pullRequest) {
            BackfillPullRequestDescriptionJob::dispatch($pullRequest['repo'], $pullRequest['number'])
                ->delay(self::SECONDS_BETWEEN_JOBS * $index);
        }
    }

    /**
     * The open pull requests Yak opened, ordered by repository and number: a task's own pull request
     * (the newest task when follow-ups share one) and a thread's extra-repository pull request.
     *
     * @return list<array{repo: string, number: int}>
     */
    public static function openPullRequests(?string $repoSlug = null): array
    {
        $found = [];

        $tasks = YakTask::query()->withoutGlobalScopes()
            ->whereNotNull('pr_number')
            ->whereNull('pr_closed_at')
            ->whereNull('pr_merged_at')
            ->where('targets_external_pr', false)
            ->where('mode', '!=', TaskMode::Review)
            ->when($repoSlug !== null, fn ($query) => $query->where('repo', $repoSlug))
            ->get(['repo', 'pr_number']);

        $rows = ThreadRepository::query()->openPullRequests()
            ->whereNotNull('pull_request_number')
            ->when($repoSlug !== null, fn ($query) => $query->where('repo', $repoSlug))
            ->get(['repo', 'pull_request_number']);

        foreach ($tasks as $task) {
            $found["{$task->repo}#{$task->pr_number}"] = ['repo' => (string) $task->repo, 'number' => (int) $task->pr_number];
        }

        foreach ($rows as $row) {
            $found["{$row->repo}#{$row->pull_request_number}"] ??= ['repo' => (string) $row->repo, 'number' => (int) $row->pull_request_number];
        }

        $pullRequests = array_values($found);
        usort($pullRequests, fn (array $first, array $second): int => [$first['repo'], $first['number']] <=> [$second['repo'], $second['number']]);

        return $pullRequests;
    }
}
