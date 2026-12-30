<?php

use App\Enums\NotificationType;
use App\Jobs\CleanupJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\ProcessWebhookJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\YakTask;

it('sends each task job to its queue, with a time limit and retries to match', function (string $job, string $queue, int $timeout) {
    $job = new $job(YakTask::factory()->make(['id' => 1]));

    expect($job->queue)->toBe($queue)
        ->and($job->timeout)->toBe($timeout)
        // A job that outlives retry_after is handed to a second worker while it still runs.
        ->and(config('queue.connections.database.retry_after'))->toBe(7800)->toBeGreaterThan($timeout)
        ->and(config('queue.connections.redis.retry_after'))->toBe(7800);
})->with([
    [RunYakJob::class, 'yak-claude', 900],
    [RetryYakJob::class, 'yak-claude', 3600],
    [ResearchYakJob::class, 'yak-claude', 3600],
    // One-shot runs have their own queue, so they never take every worker a thread needs.
    [SetupYakJob::class, 'yak-one-shots', 7200],
]);

it('sends the review job to the one-shot queue', function () {
    expect((new RunYakReviewJob(YakTask::factory()->make(['id' => 1])))->queue)->toBe('yak-one-shots');
});

it('retries an agent job with growing waits, and never retries a setup', function () {
    $task = YakTask::factory()->make(['id' => 1]);

    foreach ([new RunYakJob($task), new RetryYakJob($task), new ResearchYakJob($task)] as $job) {
        expect($job->backoff)->toBe([1, 5, 10]);
    }
    expect((new SetupYakJob($task))->tries)->toBe(1);
});

it('runs housekeeping jobs on the default queue with a short time limit and growing waits', function () {
    $task = YakTask::factory()->make(['id' => 1]);
    $jobs = [
        new ProcessCIResultJob($task, true),
        new ProcessWebhookJob,
        new CreatePullRequestJob($task),
        new SendNotificationJob($task, NotificationType::Progress, 'test'),
        new CleanupJob,
    ];

    foreach ($jobs as $job) {
        expect($job->queue)->toBe('default')
            ->and($job->timeout)->toBe(30)
            ->and($job->backoff)->toBe([1, 5, 10]);
    }
});
