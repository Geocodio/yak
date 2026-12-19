<?php

namespace App\Jobs\Threads;

use App\Enums\TaskStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RunYakReviewJob;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;

/**
 * Starts a deep review that waits for the shared Claude account's usage limit to reset, now. It clears the hold and
 * queues the review job again with a one-shot override of the usage cap check; every other check stays.
 */
class ResumeDeepReviewJob extends ThreadActionJob
{
    public static function kind(string $repo, int $number): string
    {
        return "resume-deep:{$repo}#{$number}";
    }

    public function __construct(int $actionRunId, public readonly string $repo, public readonly int $number)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return "Yak couldn't resume the deep review. Try again.";
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->findOrFail($run->subject_id);
        $row = app(ThreadReviews::class)->rowFor($thread, $this->number, $this->repo);
        $review = $row === null ? null : PrReview::query()->withoutGlobalScopes()->where('pr_url', $row['pullRequest']['url'])->whereNull('dismissed_at')->latest('id')->first();
        $task = $review === null ? null : YakTask::query()->find($review->yak_task_id);

        if ($review === null || $task === null || ! isset($review->deep_review['held']) || $task->status !== TaskStatus::Pending) {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'The deep review is no longer held.', [], 422);
        }

        $run->heartbeat('Starting the deep review');
        $review->update(['deep_review' => [...$review->deep_review, 'held' => null, 'usage_override' => true]]);

        // The held job waits in the queue holding the task's unique lock.
        (new UniqueLock(Cache::driver()))->release(new RunYakReviewJob($task));
        app(AgentJobDispatcher::class)->dispatch($task, RunYakReviewJob::class);
        ThreadPageRevision::bump($thread->id);
    }
}
