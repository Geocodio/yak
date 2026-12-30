<?php

namespace App\Services\Reviews\App;

use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RecordReviewVideoJob;
use App\Jobs\Reviews\StartReviewCasesJob;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use Illuminate\Support\Facades\Cache;

/** Starts the work of Yak on a pull request that the App and Video places show. */
class ReviewCasePicking
{
    /** Commits often come in a row, so the cases are picked for the last one. */
    private const int WAIT_AFTER_COMMITS_MINUTES = 5;

    public function __construct(private readonly ReviewCopyCases $cases, private readonly AgentJobDispatcher $jobs) {}

    /**
     * Asks GitHub in a job which commit is the head, then picks the cases for it unless Yak did that already. Every visit
     * to a review comes here, so only `$isRetry`, a person who asks again, starts over after a failure.
     *
     * @param  string|null  $pushedSha  the head after new commits; the cases then wait, and are picked if it is still the head
     */
    public function request(Repository $repository, int $number, ?string $pushedSha = null, bool $isRetry = false): void
    {
        if (! ReviewCopies::hasHostname() || ($pushedSha !== null && ! ReviewCaseSet::query()->where('repository_id', $repository->id)->where('pr_number', $number)->exists())) {
            return;
        }

        StartReviewCasesJob::dispatch($repository->id, $number, $isRetry, $pushedSha)->delay($pushedSha !== null ? now()->addMinutes(self::WAIT_AFTER_COMMITS_MINUTES) : null);
    }

    /**
     * Picks the cases for a commit once, or makes the one case that a person asked for.
     */
    public function pick(Repository $repository, int $number, string $headSha, string $baseSha, ?User $person = null, ?string $request = null, bool $isRetry = false): ReviewCaseSet
    {
        return Cache::lock("review-cases:{$repository->id}:{$number}", 10)->block(5, function () use ($repository, $number, $headSha, $baseSha, $person, $request, $isRetry): ReviewCaseSet {
            $of = ['repository_id' => $repository->id, 'pr_number' => $number, 'head_sha' => $headSha, 'user_id' => $person?->id];
            $known = $person === null ? ReviewCaseSet::query()->where($of)->when($isRetry, fn ($query) => $query->where('status', '!=', 'failed'))->latest('id')->first() : null;

            if ($known !== null) {
                return $known;
            }

            if ($person === null) {
                ReviewCaseSet::query()->where($of)->delete();
            }

            $set = ReviewCaseSet::query()->create([...$of, 'base_sha' => $baseSha, 'request' => $request, 'status' => 'picking']);
            $task = $this->task($repository, $number, TaskMode::ReviewCases, "Pick the cases of PR #{$number}", ['head_sha' => $headSha, 'base_sha' => $baseSha, 'set_id' => $set->id]);
            $set->update(['yak_task_id' => $task->id]);
            $this->jobs->dispatch($task, PickReviewCasesJob::class);

            return $set;
        });
    }

    /**
     * Shows the new cases in the copies that wait for them: the first one, or the one a person asked for. A copy that
     * somebody already uses stays as it is until that person picks a case.
     */
    public function showIn(ReviewCaseSet $set): void
    {
        $key = collect($set->plan['cases'] ?? [])->sortBy(fn (array $case): int => $case['kind'] === 'page' ? 0 : 1)->first()['key'] ?? null;

        if ($key === null) {
            return;
        }

        ReviewCopy::query()->withoutGlobalScopes()->where('repository_id', $set->repository_id)->where('pr_number', $set->pr_number)
            ->where('review_side', 'head')->where('current_commit_sha', $set->head_sha)->where('status', DeploymentStatus::Running->value)
            ->when($set->user_id !== null, fn ($query) => $query->where('review_user_id', $set->user_id), fn ($query) => $query->whereNotNull('review_user_id'))
            ->get()
            ->filter(fn (ReviewCopy $copy): bool => $set->user_id !== null || (($copy->review_state['case'] ?? null) === null && ! $this->cases->needsCleanData($copy)))
            ->each(fn (ReviewCopy $copy) => $this->cases->choose($copy, $set, $key));
    }

    /** The newest recording of a pull request that was made outside Yak. */
    public function video(Repository $repository, int $number): ?YakTask
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::ReviewVideo)->where('external_id', self::externalId(TaskMode::ReviewVideo, $repository, $number))->latest('id')->first();
    }

    /** Films the pull request. A second click joins the recording that runs. */
    public function record(Repository $repository, int $number, string $headSha, string $baseSha): YakTask
    {
        return Cache::lock("review-video:{$repository->id}:{$number}", 10)->block(5, function () use ($repository, $number, $headSha, $baseSha): YakTask {
            $running = $this->video($repository, $number);

            if ($running !== null && in_array($running->status->value, TaskStatus::activeValues(), true)) {
                return $running;
            }

            $task = $this->task($repository, $number, TaskMode::ReviewVideo, "Record a video of PR #{$number}", ['head_sha' => $headSha, 'base_sha' => $baseSha]);
            $this->jobs->dispatch($task, RecordReviewVideoJob::class);

            return $task;
        });
    }

    /**
     * The task has no pull request address: everything that writes to GitHub looks for one, and this work never does.
     *
     * @param  array<string, mixed>  $context
     */
    private function task(Repository $repository, int $number, TaskMode $mode, string $description, array $context): YakTask
    {
        return YakTask::query()->create([
            'mode' => $mode,
            'source' => 'review',
            'description' => $description,
            'repo' => $repository->slug,
            'external_id' => self::externalId($mode, $repository, $number),
            'context' => json_encode(['pr_number' => $number, ...$context], JSON_THROW_ON_ERROR),
            'status' => 'pending',
        ]);
    }

    private static function externalId(TaskMode $mode, Repository $repository, int $number): string
    {
        return "{$mode->value}:{$repository->id}:{$number}";
    }
}
