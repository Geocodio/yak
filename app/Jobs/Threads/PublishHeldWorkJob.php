<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\StackProgress;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\UnpushedCommits;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pushes the commits that one thread of a private family kept in its sandbox and opens its pull requests, after the
 * owner agreed. A thread that works again publishes at the end of its turn, so it is left alone.
 */
class PublishHeldWorkJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    /** The job releases itself while its sandbox waits for a place, and waiting is never a failure. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** A job that a worker lost is started again after this time. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-claude');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(ThreadSandbox $sandbox, UnpushedCommits $unpushed, ThreadRepositoryPullRequests $repositories, OpenPullRequest $openPullRequest, ChildOutcomeRecorder $outcomes): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null || ! $thread->isOpen() || ThreadPublishGuard::waitsForOwner($thread) || ThreadTurns::activeTurn($thread) !== null) {
            return;
        }

        $sandbox->holdAwake($thread, $this->timeout, 'publish-held-work');

        try {
            if (! $sandbox->ensureAwake($thread)->ready) {
                $this->release(30);

                return;
            }

            $unpushed->push($thread->refresh());

            if ($thread->unpushed_commits_error !== null && $thread->unpushed_commits_attempts < UnpushedCommits::SWEEP_ATTEMPTS) {
                $this->release(300);

                return;
            }

            if ($thread->unpushed_commits_error === null) {
                // The end of each finished turn committed its files already. What is still loose is from a turn that was stopped or failed.
                $repositories->publishChangedRepositories($thread, commitsLooseFiles: false);

                if (! $thread->isChild() || $thread->opens_pull_request) {
                    $openPullRequest->openAfterTurn($thread->refresh());
                }

                $outcomes->recordPublished($thread);
            }
        } finally {
            $sandbox->releaseHold($thread, 'publish-held-work');
            $sandbox->pauseIfIdle($thread);
        }

        if ($thread->isChild()) {
            $outcomes->removeSandbox($thread->refresh());
        }

        app(StackProgress::class)->check($thread->id);
    }

    public function failed(?\Throwable $exception): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($this->threadId)->where('unpushed_commits_error', ThreadPublishGuard::HELD_MESSAGE)
            ->update(['unpushed_commits_error' => mb_substr(SecretRedactor::redact($exception?->getMessage() ?? 'The job stopped.'), 0, 500)]);
    }
}
