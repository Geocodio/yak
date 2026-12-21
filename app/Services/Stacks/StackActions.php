<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\JointTestState;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\DeliverStackNoteJob;
use App\Jobs\StopStackJob;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\NothingToStart;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use App\Support\SecretRedactor;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The actions of a stack that a person starts, for the web and for the app. Each one takes
 * its lock, checks for a repeat and refuses with a typed exception.
 */
class StackActions
{
    public function __construct(
        private readonly ChildSpawner $spawner,
        private readonly StopStack $stopStack,
        private readonly ChildAwakeLimit $awakeLimit,
        private readonly ChildOverrides $overrides,
        private readonly ThreadTurns $turns,
        private readonly ChildCardPublisher $cards,
        private readonly StackEvents $events,
        private readonly ThreadActions $actions,
    ) {}

    /**
     * Adds a sub-thread. A repeat with the same key returns the same child and creates nothing;
     * it only starts a child whose first start was lost.
     */
    public function addChild(Thread $parent, User $actor, string $name, string $brief, ThreadKind $kind, ?string $model, ?string $spawnKey, ?string $effort = null): Thread
    {
        try {
            $child = $this->spawner->spawn($parent, $name, $brief, $kind, $model, actor: $actor, spawnKey: $spawnKey, effort: $effort, isWrittenByPerson: true);
        } catch (StackRuleViolation $violation) {
            if ($violation->errorCode !== null) {
                throw $violation->toRefusal();
            }

            if ($violation->field === null) {
                Log::warning('A sub-thread refusal had neither a code nor a field', ['reason' => $violation->getMessage()]);
            }

            throw $violation->toValidationException();
        }

        if ($child->wasRecentlyCreated || $this->needsStart($child)) {
            $this->spawner->requestStart($child);
        }

        return $child;
    }

    /**
     * Starts a sub-thread again on its own branch and pull request, with a new brief or the text of the error. It works
     * for the person who wrote the new brief; without a change of the text it keeps the person it worked for. Everybody
     * who wrote a brief or pressed stays on the list of people who asked. A press while the sub-thread works, or that another press is already handling, changes nothing.
     * Messages that wait stay in the queue and run after it. `$isPersonRequest` is true only when a person pressed
     * "Run again". An automatic new try or send-back goes on with another text than the brief, so it passes the
     * `$speaker` of the turn that wrote that text.
     *
     * @return bool Whether the sub-thread works again or waits for its first start.
     */
    public function rerun(Thread $child, ?User $actor, ?string $brief = null, ?string $errorText = null, bool $isPersonRequest = false, ?TurnSpeaker $speaker = null, ?string $sendKey = null): bool
    {
        $lock = self::rerunLock($child);

        if (! $lock->get()) {
            return false;
        }

        try {
            $isReset = false;
            $newBrief = filled($brief) && trim((string) $brief) !== trim((string) $child->brief) ? trim((string) $brief) : null;

            $this->withRootLock($child, function (Thread $root) use ($child, $actor, $newBrief, $isPersonRequest, &$isReset): void {
                $isReset = $this->resetForRerun($root, $child, $actor, $newBrief, $isPersonRequest);
            });

            $child = $this->freshChild($child);

            if (! $isReset || ! $this->startAgain($child, $newBrief, $errorText, $speaker, $sendKey)) {
                return false;
            }

            $this->cards->publish($child);
            $this->events->recordBetween($child->rootThread(), $child, 'brief', $newBrief ?? 'Run again');
            $this->actions->record($child->rootThread(), 'stack.rerun', $isPersonRequest ? $actor : null, ['text' => $child->shortName()]);

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The lock that a rerun of the sub-thread holds. Its request is written within the first seconds of it.
     */
    public static function rerunLock(Thread $child): Lock
    {
        return Cache::lock("stack-rerun:{$child->id}", 30);
    }

    /**
     * A sub-thread that never had a turn gets its normal first start, with its whole brief. Any other starts a turn of
     * the first kind at once, so the work ends as it would have the first time: pushed, through CI, to its pull request.
     */
    private function startAgain(Thread $child, ?string $brief, ?string $errorText, ?TurnSpeaker $speaker, ?string $sendKey = null): bool
    {
        if (! $child->runs()->exists()) {
            $this->spawner->requestStart($child);

            return true;
        }

        $task = $child->headTask();

        if ($task === null) {
            return false;
        }

        // Yak writes this request for the person whose work it is, so it names them and no page shows it as their words.
        $speaker ??= TurnSpeaker::betweenThreads(ActiveRequester::ofSubThread($child));
        $request = $this->turns->steer($child, $this->rerunPrompt($brief, $errorText), null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: $sendKey, isQueueOnly: true, author: $speaker);

        try {
            $this->turns->startRequest($task, $request->id, TaskRunKind::Initial);
        } catch (ThreadBusy|NothingToStart) {
            $request->withdraw();

            return false;
        }

        return true;
    }

    /**
     * Clears what the last attempt left, under the root lock. Returns false when the sub-thread works already.
     */
    private function resetForRerun(Thread $root, Thread $child, ?User $actor, ?string $brief, bool $isPersonRequest): bool
    {
        $child = $this->freshChild($child);

        if (! $child->isChild() || ! $child->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
        }

        if ($root->stack_stopped_at !== null) {
            throw ThreadActionRefused::because(ThreadActionRefused::STACK_STOPPED, 'This stack is stopped.');
        }

        if (ThreadTurns::activeTurn($child) !== null) {
            return false;
        }

        if (! $child->runs()->exists() && ! app(PublicTextChecks::class)->briefIsSent($child)) {
            throw ThreadActionRefused::because('brief_waiting', 'Send the text to the public repo first. The sub-thread starts when you do.');
        }

        $task = $child->tasks()->oldest()->firstOrFail();
        $part = ThreadPlanPart::query()->where('child_thread_id', $child->id)->with('plan')->first();
        $child->asked_by_user_ids = ThreadRequesters::withPeople($child->asked_by_user_ids, $child->brief_by_user_id, $isPersonRequest ? $actor?->id : null);

        if ($brief !== null) {
            $child->brief = $brief;
            $child->brief_by_user_id = $actor?->id;

            if (! $child->runs()->exists()) {
                app(PublicTextChecks::class)->recordPersonEdit($child, $brief);
            }

            $task->description = $brief;
            $part?->writtenBy($actor?->id)->forceFill(['brief' => $brief])->save();
        }

        // Only a person who pressed "Run again" gives the sub-thread its automatic tries back, also the send-backs of a joint test.
        if ($isPersonRequest) {
            $child->failure_retries = 0;
            $task->attempts_at_manual_retry = $task->attempts;
            $part?->forceFill(['send_backs' => 0])->save();

            if ($part?->plan?->joint_test_state === JointTestState::Failed) {
                $part->mustPushAgain();
            }
        }

        $task->save();
        $child->forceFill([
            'result_summary' => null,
            'taken_over_at' => null,
            'taken_over_by_user_id' => null,
            // One that waits for its first start keeps its place in the line.
            'queued_for_slot_at' => $child->runs()->exists() ? null : $child->queued_for_slot_at,
            'start_requested_at' => null,
            // The first start builds the sandbox anew, so what stopped the last try is no longer true.
            ...($child->blocked_reason === ThreadBlockReason::RestoreFailed && ! $child->runs()->exists() ? ['blocked_reason' => null, 'blocked_at' => null] : []),
            'queue_paused_reason' => null,
            'queue_paused_by_user_id' => null,
            'queue_paused_at' => null,
        ])->save();

        // An answer to the last attempt that nobody has read yet describes work that is run again.
        StackThreadMessage::query()->where('from_thread_id', $child->id)->whereIn('kind', [StackThreadMessageKind::Result, StackThreadMessageKind::Failure])->whereNull('delivered_at')->update(['delivered_at' => now()]);

        return true;
    }

    private function rerunPrompt(?string $brief, ?string $errorText): string
    {
        $parts = [StackText::RERUN . ' Keep the same branch and the same pull request.'];

        if ($errorText !== null && trim($errorText) !== '') {
            $parts[] = "The last attempt stopped with this error:\n" . SecretRedactor::redact(trim($errorText)) . "\n\nFix the cause and finish the work.";
        }

        if ($brief !== null) {
            $parts[] = "The brief is now:\n" . $brief;
        }

        return implode("\n\n", $parts);
    }

    /**
     * Stamps the stack as stopped and queues the stop. A repeat queues it again only while a turn still runs.
     * The job is pushed after the stamp commits, so it never runs before the stamp is visible. A failed push
     * leaves the stamp, and a repeat queues the stop again while a turn still runs.
     */
    public function stop(Thread $thread, ?User $actor = null): void
    {
        $this->withRootLock($thread, function (Thread $root) use ($actor): void {
            if ($root->stack_stopped_at === null) {
                $root->forceFill(['stack_stopped_at' => now()])->save();
                StopStackJob::dispatch($root->id)->afterCommit();
                DB::afterCommit(fn () => $this->actions->record($root, 'stack.stopped', $actor));

                return;
            }

            if ($this->stopStack->hasActiveTurn($root)) {
                StopStackJob::dispatch($root->id)->afterCommit();
            }
        });
    }

    /**
     * Saves the limit and queues a start for each waiting child when a slot is free.
     */
    public function setLimit(Thread $thread, int $limit, ?User $actor = null): void
    {
        $queued = [];

        $this->withRootLock($thread, function (Thread $root) use ($limit, $actor, &$queued): void {
            $this->awakeLimit->set($root, $limit);
            $label = $root->child_awake_limit === 0 ? 'as many as fit' : (string) $root->child_awake_limit;
            DB::afterCommit(fn () => $this->actions->record($root, 'stack.limit', $actor, ['text' => $label]));

            if ($root->stack_stopped_at !== null || ! $this->awakeLimit->hasFreeSlot($root)) {
                return;
            }

            $queued = Thread::query()->withoutGlobalScopes()
                ->where('parent_thread_id', $root->id)
                ->whereNotNull('queued_for_slot_at')
                ->where('status', ThreadStatus::Open->value)
                ->orderBy('queued_for_slot_at')
                ->orderBy('id')
                ->get()
                ->all();
        });

        // Pushed after the lock is released, so a failed push cannot leave a claim behind a commit.
        foreach ($queued as $child) {
            $this->spawner->requestStart($child);
        }
    }

    public function takeOver(Thread $child, User $actor): void
    {
        $this->withRootLock($child, function () use ($child, $actor): void {
            $child = $this->freshChild($child);

            if ($child->taken_over_at !== null) {
                return;
            }

            $this->assertFailedChild($child);
            $this->overrides->takeOver($child, $actor);
        });
    }

    public function split(Thread $child, User $actor): void
    {
        $this->withRootLock($child, function () use ($child, $actor): void {
            $child = $this->freshChild($child);

            if ($child->split_requested_at !== null) {
                $this->redeliverNotes($child);

                return;
            }

            $this->assertFailedChild($child);

            $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);

            if (! $parent->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'The main thread is closed, so it cannot split this work.');
            }

            $this->assertNotTakenOver($child, $actor);
            $child->forceFill(['split_requested_at' => now()])->save();
            $this->overrides->split($child, $actor);
        });
    }

    public function drop(Thread $child, User $actor): void
    {
        $this->withRootLock($child, function () use ($child, $actor): void {
            $child = $this->freshChild($child);

            if (! $child->isOpen() && $child->close_reason === 'dropped') {
                $this->redeliverNotes($child);

                return;
            }

            $this->assertFailedChild($child);
            $this->assertNotTakenOver($child, $actor);
            $this->overrides->drop($child, $actor);
        });
    }

    /**
     * Runs the callback inside the root thread's row lock, the one lock every stack action takes.
     *
     * @param  Closure(Thread): void  $callback
     */
    private function withRootLock(Thread $thread, Closure $callback): void
    {
        $rootId = $thread->rootThread()->id;

        ShortLockWait::threadTransaction(function () use ($rootId, $callback): void {
            $callback(Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($rootId));
        });
    }

    private function freshChild(Thread $child): Thread
    {
        return Thread::query()->withoutGlobalScopes()->findOrFail($child->id);
    }

    private function assertFailedChild(Thread $child): void
    {
        if (! $child->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
        }

        $state = StackListing::state($child);

        if ($state !== 'failed') {
            throw ThreadActionRefused::because(ThreadActionRefused::CHILD_NOT_FAILED, 'Only a sub-thread that failed can be taken over, split or dropped.', ['state' => $state]);
        }
    }

    private function assertNotTakenOver(Thread $child, User $actor): void
    {
        $takenOver = SubThreadState::takenOver($child, $actor);

        if ($takenOver !== null) {
            throw ThreadActionRefused::because(ThreadActionRefused::CHILD_NOT_FAILED, "{$takenOver}, so the main thread no longer waits for it.", ['state' => 'failed', 'takenOver' => true]);
        }
    }

    /**
     * The notes of a person about this child that no job has delivered yet.
     *
     * @return Collection<int, StackThreadMessage>
     */
    public function undeliveredNotes(Thread $child): Collection
    {
        return StackThreadMessage::query()
            ->where('from_thread_id', $child->id)
            ->whereNotNull('from_user_id')
            ->whereNull('delivered_at')
            ->get();
    }

    private function redeliverNotes(Thread $child): void
    {
        foreach ($this->undeliveredNotes($child) as $note) {
            DeliverStackNoteJob::dispatch($note->id)->afterCommit();
        }
    }

    private function needsStart(Thread $child): bool
    {
        return $child->isOpen() && $child->queued_for_slot_at === null && ! $child->runs()->exists();
    }
}
