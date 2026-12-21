<?php

namespace App\Services\Threads;

use App\Enums\QueuePauseReason;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\RetryQueuedMessageStartJob;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Holds\HoldAnswerers;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * The one owner of "start the next waiting request": one turn per request, the oldest first, driven by the person
 * who wrote it. A completed turn, a resume, a cleared block and `/clear` all come here. After a failed, stopped or
 * interrupted turn the requests stay queued, unless the person's own action asks for a start after any turn. While a
 * decision holds the queue, only the request that builds its variants starts.
 */
class QueuedMessageRunner
{
    private const LOCK_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 5;

    private const MAX_ATTEMPTS = 6;

    private const RETRY_SECONDS = 10;

    public function __construct(private readonly ThreadTurns $turns) {}

    /**
     * The new turn, or null when nothing was started. Only the thread's latest run starts a turn, so a repeated call
     * for an older run starts nothing, and a repeated call for the latest run finds its request already taken. A
     * start that meets a lock that stays held is retried by a delayed job, so the requests are not left waiting for
     * the person to send again.
     */
    public function afterTurn(TaskRun $run, int $attempt = 1, bool $startAfterAnyTurn = false): ?TaskRun
    {
        $threadId = $run->thread_id;

        if ($threadId === null || ! $this->isLatestRun($run)) {
            return null;
        }

        // After a failed or stopped turn the requests stay queued, but a parked job goes again: it checks the thread itself.
        if (! $startAfterAnyTurn && $run->turn_state !== TurnState::Completed) {
            return $this->underLock(
                $threadId,
                function () use ($run, $threadId): null {
                    $thread = Thread::query()->find($threadId);

                    if ($thread !== null && $this->isLatestRun($run)) {
                        $this->dispatchHeldStarts($thread);
                    }

                    return null;
                },
                fn () => null,
            );
        }

        return $this->underLock(
            $threadId,
            fn (): ?TaskRun => $this->isLatestRun($run) ? $this->startLocked($threadId, $startAfterAnyTurn, null, null) : null,
            fn () => $this->retryLater($run, $attempt, $startAfterAnyTurn),
        );
    }

    /**
     * Starts the thread's next waiting request, or `$requestId` when it still waits. Nothing starts while the thread
     * is closed, has no repository, is blocked, is paused (unless `$ignoresPause`), runs a turn, waits on an answer,
     * or its head is a follow-up task that has not started yet. A named request of a {@see PublicTextChecks} also
     * waits when the work was stopped after it was written. `$resumedBecause` names why a block cleared, for the
     * handover line.
     */
    public function startNext(Thread $thread, bool $ignoresPause = false, ?int $requestId = null, int $attempt = 1, ?string $resumedBecause = null): ?TaskRun
    {
        return $this->underLock(
            $thread->id,
            fn (): ?TaskRun => $this->startLocked($thread->id, $ignoresPause, $requestId, $resumedBecause),
            fn () => $this->retryThreadLater($thread, $ignoresPause, $requestId, $attempt),
        );
    }

    /**
     * @param  Closure(): ?TaskRun  $start
     * @param  Closure(): null  $retry
     */
    private function underLock(int $threadId, Closure $start, Closure $retry): ?TaskRun
    {
        try {
            return Cache::lock("thread-queued-start:{$threadId}", self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $start);
        } catch (LockTimeoutException) {
            return $retry();
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 503) {
                return $retry();
            }

            report($exception);

            return null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function retryLater(TaskRun $run, int $attempt, bool $startAfterAnyTurn): null
    {
        if ($attempt < self::MAX_ATTEMPTS) {
            RetryQueuedMessageStartJob::dispatch($run->id, $attempt + 1, $startAfterAnyTurn)->delay(now()->addSeconds(self::RETRY_SECONDS * $attempt));
        } else {
            report(new \RuntimeException("Queued messages of thread {$run->thread_id} still could not start after {$attempt} attempts."));
        }

        return null;
    }

    private function retryThreadLater(Thread $thread, bool $ignoresPause, ?int $requestId, int $attempt): null
    {
        if ($attempt < self::MAX_ATTEMPTS) {
            $latestRunId = (int) TaskRun::query()->where('thread_id', $thread->id)->max('id');
            RetryQueuedMessageStartJob::dispatch($latestRunId, $attempt + 1, $ignoresPause, $thread->id, $requestId)->delay(now()->addSeconds(self::RETRY_SECONDS * $attempt));
        } else {
            report(new \RuntimeException("Queued messages of thread {$thread->id} still could not start after {$attempt} attempts."));
        }

        return null;
    }

    /**
     * Reads the database, so it is asked again inside the lock.
     *
     * @phpstan-impure
     */
    private function isLatestRun(TaskRun $run): bool
    {
        return TaskRun::query()->where('thread_id', $run->thread_id)->max('id') === $run->id;
    }

    /**
     * Whether a waiting request could start now: the thread is open, has a repository, is not blocked, runs no turn,
     * waits on no answer, and its head is no follow-up task that is about to start its own turn.
     */
    public function isFree(Thread $thread): bool
    {
        $head = $thread->headTask();

        return $head !== null
            && $thread->hasRepository()
            && $thread->status === ThreadStatus::Open
            && $thread->blocked_reason === null
            && ! $thread->lostPrivateAccess()
            && ThreadTurns::activeTurn($thread) === null
            && $head->status !== TaskStatus::AwaitingClarification
            && ($head->parent_task_id === null
                || ! in_array($head->status, [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying], true)
                || TaskRun::query()->where('yak_task_id', $head->id)->exists());
    }

    private function startLocked(int $threadId, bool $ignoresPause, ?int $requestId, ?string $resumedBecause): ?TaskRun
    {
        $thread = Thread::query()->find($threadId);
        $head = $thread?->headTask();

        if ($thread !== null) {
            $this->dispatchHeldStarts($thread);
        }

        if ($thread === null
            || $head === null
            || ! $this->isFree($thread)
            || ($thread->queue_paused_reason !== null && $thread->queue_paused_reason !== QueuePauseReason::Decision && ! $ignoresPause)) {
            return null;
        }

        $request = match (true) {
            $thread->queue_paused_reason === QueuePauseReason::Decision && ! $ignoresPause => $this->heldBuildFor($thread, $requestId),
            $requestId !== null => PendingSteeringMessage::queuedRequestsFor($thread)->whereKey($requestId)->first(),
            default => PendingSteeringMessage::nextRequestFor($thread),
        };

        if ($request === null || ($requestId !== null && ! $ignoresPause && PublicTextChecks::holdsRequest($thread, $request))) {
            return null;
        }

        // No queued request starts a turn while a step is held, but its answer or a taken-back allowance; the queue goes on once it is answered.
        if ($request->held_job !== null || (StepHold::gateClosedFor($thread->id, $request->isHoldAnswer() ? $request->uuid : null) && ! HoldAnswerers::narrowsPermission($thread, $request->intent, $request->author_user_id))) {
            return null;
        }

        if (ClearCommand::matches((string) $request->text)) {
            $this->clear($thread, $head, $request);

            return null;
        }

        if ($request->starts_as === PendingSteeringMessage::STARTS_AS_FOLLOW_UP_TASK && $this->startAsFollowUpTask($head, $request)) {
            $this->handOver($thread, $request, $resumedBecause);

            return null;
        }

        $kind = $request->starts_as === PendingSteeringMessage::STARTS_AS_REPOSITORY_EVENT ? TaskRunKind::RepositoryEvent : TaskRunKind::FollowUp;

        try {
            $run = $this->turns->startRequest($head, $request->id, $kind);
        } catch (ThreadBusy|ThreadNotOwnedByYak|NothingToStart|ThreadActionRefused) {
            return null;
        }

        $this->handOver($thread, $request, $resumedBecause);

        return $run;
    }

    /**
     * Dispatches again every job whose start a held step blocked, once no step is held and no turn runs. Each job
     * checks the thread itself, as on its first try; its follow-up task need not have a turn yet, so this comes
     * before {@see isFree()}. A row stays when its dispatch fails.
     */
    private function dispatchHeldStarts(Thread $thread): void
    {
        if (StepHold::gateClosedFor($thread->id) || ThreadTurns::activeTurn($thread) !== null) {
            return;
        }

        $ids = PendingSteeringMessage::queuedRequestsFor($thread)->whereNotNull('held_job')->pluck('id');

        foreach ($ids as $id) {
            // One row at a time: a job that cannot be restored (its class changed in a deploy) is reported and dropped,
            // and never keeps the others or the queue waiting.
            DB::transaction(function () use ($id): void {
                $row = PendingSteeringMessage::query()->whereKey($id)->whereNotNull('held_job')->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                $job = $row->heldJob();

                if ($job === null) {
                    report(new \RuntimeException("Held start {$row->id} cannot be restored."));
                    $row->failLostHeldTask();
                    $row->delete();

                    return;
                }

                try {
                    // The lock of the run that parked the job can still be held, and a dispatch it absorbs would lose the row's work.
                    if ($job instanceof ShouldBeUnique) {
                        (new UniqueLock(Cache::driver()))->release($job);
                    }

                    dispatch($job);
                } catch (Throwable $exception) {
                    report($exception);

                    return;
                }

                $row->delete();
            });
        }
    }

    /**
     * The request that builds a decision's variants, the only one that starts while the decision holds the queue, and
     * only when `$requestId` is absent or names it.
     */
    private function heldBuildFor(Thread $thread, ?int $requestId): ?PendingSteeringMessage
    {
        $build = PendingSteeringMessage::decisionBuildFor($thread);

        return $build !== null && ($requestId === null || $requestId === $build->id) ? $build : null;
    }

    /**
     * Says who Claude works for now and tells that person: the handover line and a push, both only once the thread
     * has shared work. A failure here never fails the start.
     */
    private function handOver(Thread $thread, PendingSteeringMessage $request, ?string $resumedBecause): void
    {
        if (in_array($request->source, [...PendingSteeringMessage::NAMED_SOURCES, PendingSteeringMessage::AGENT_SOURCE], true)) {
            return;
        }

        rescue(function () use ($thread, $request, $resumedBecause): void {
            $actions = app(ThreadActions::class);

            if (! $actions->hasSharedWork($thread)) {
                return;
            }

            $requester = $request->author_user_id === null ? null : User::query()->find($request->author_user_id);
            $waitedSeconds = (int) ($request->created_at?->diffInSeconds(now(), true) ?? 0);
            $actions->recordHandover($thread, $requester, $request->author_name, $waitedSeconds, $resumedBecause);

            if ($requester !== null) {
                app(ThreadPush::class)->send(PushEvent::RequestStarted, $thread, [$requester], 'Yak started your request: ' . Str::limit((string) $request->text, 80, ''), 'request-' . ($request->uuid ?? "row-{$request->id}"));
            }
        });
    }

    /**
     * A waiting `/clear` moves the conversation to a new thread once: its row goes first, so the new thread, which
     * starts the next waiting request, never meets the same `/clear` again.
     */
    private function clear(Thread $thread, YakTask $head, PendingSteeringMessage $request): void
    {
        $isTaken = DB::transaction(function () use ($request): bool {
            $locked = PendingSteeringMessage::query()->whereKey($request->id)->queuedRequests()->lockForUpdate()->with('attachments')->first();

            if ($locked === null) {
                return false;
            }

            PendingSteeringMessage::recordDrained(collect([$locked]), isFoldedWithoutRun: false);
            $locked->withdraw();

            return true;
        });

        if ($isTaken) {
            ClearCommand::apply($thread, $head);
        }
    }

    /**
     * Turns a channel request into its own follow-up task on the conversation, so the finisher that follows the task
     * still re-requests the reviewer, posts the review's replies and keeps the request's text for CI prompts. The
     * follow-up's job starts the turn, under the request's sender. Returns false when the head takes no follow-up or
     * the request is gone: the request then starts as a thread turn.
     */
    private function startAsFollowUpTask(YakTask $head, PendingSteeringMessage $request): bool
    {
        $child = DB::transaction(function () use ($head, $request): ?YakTask {
            $locked = PendingSteeringMessage::query()->whereKey($request->id)->queuedRequests()->lockForUpdate()->with('attachments')->first();

            if ($locked === null) {
                return null;
            }

            $child = app(FollowUpTaskFactory::class)->create(
                $head,
                (string) $locked->text,
                $locked->source === 'github_review' ? 'github' : (string) $locked->source,
                authorName: $locked->author_name,
                reRequestReviewFrom: array_filter([(string) $locked->reviewer_login]),
                attachments: $locked->attachments,
                replier: $locked->author_user_id === null ? null : User::query()->find($locked->author_user_id),
                reviewFeedback: $locked->review_feedback,
                channelCard: $locked->channel_card,
            );

            if ($child !== null) {
                PendingSteeringMessage::recordDrained(collect([$locked]), isFoldedWithoutRun: true);

                if ($child->id !== $head->id) {
                    $child->forceFill(['senders_recorded_at' => now()])->save();
                }

                $locked->delete();
            }

            return $child;
        });

        return $child !== null;
    }
}
