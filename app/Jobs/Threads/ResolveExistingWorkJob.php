<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;
use App\Services\Threads\ThreadStarter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Checks with GitHub that the pull request or branch a new thread was asked to continue can be continued, then starts
 * the thread's first turn on it. A reason it cannot be continued ends the {@see ActionRun} as failed, which the thread
 * page shows with a Retry.
 */
class ResolveExistingWorkJob implements ShouldQueue
{
    use Queueable;

    public const string KIND = 'resolve-existing-work';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $threadId, public int $taskId, public int $runId, public ?int $pullRequest, public ?string $branch)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(ExistingWorkResolver $resolver, ThreadStarter $starter): void
    {
        $run = ActionRun::query()->find($this->runId);
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $task = YakTask::query()->find($this->taskId);

        if ($run === null || $run->status !== 'pending' || $thread === null || $task === null) {
            return;
        }

        $run->heartbeat($this->pullRequest !== null ? "Checking pull request #{$this->pullRequest} on GitHub" : "Checking the branch {$this->branch} on GitHub");

        try {
            $existingWork = $resolver->resolve($thread->repo, $this->pullRequest, $this->branch);
        } catch (ValidationException $exception) {
            $run->fail((string) collect($exception->errors())->flatten()->first());

            return;
        }

        if ($existingWork === null) {
            $run->fail('There is no pull request or branch to continue.');

            return;
        }

        $run->heartbeat('Starting the thread');
        $starter->continueOn($thread, $task, $existingWork);
        $run->succeed();
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        ActionRun::query()->find($this->runId)?->fail('Yak could not start the thread on it. Try again.');
    }
}
