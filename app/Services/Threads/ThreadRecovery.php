<?php

namespace App\Services\Threads;

use App\Channels\GitHub\PullRequestAuthor;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RetryThreadRestoreJob;
use App\Models\PendingSteeringMessage;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Devices\ShortLockWait;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\SubThreadState;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Getting a thread going again: continue after a guard stop, retry a request that failed and retry a failed restore.
 * Shared by the web controllers and the app API.
 */
class ThreadRecovery
{
    public const DEVICE_SENTENCE = 'Your computer is working on this thread. Hand it back to Yak before continuing.';

    public const CLOSED_SENTENCE = 'This thread is closed.';

    /** Above the job's 900-second timeout, its release budget (20 x 30 seconds) and 300 seconds in the queue. */
    public const RESTORE_GUARD_SECONDS = 1800;

    public function __construct(private readonly ThreadTurns $turns, private readonly ThreadNotes $notes) {}

    /**
     * A repeat while the continuation it started is still active answers with that run.
     *
     * @throws ThreadActionRefused
     */
    public function continueTurn(Thread $thread, User $user): TaskRun
    {
        if ($thread->owner_side === ThreadOwnerSide::Device) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
        }

        if (! $thread->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, self::CLOSED_SENTENCE);
        }

        $lastRun = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
        $head = $thread->headTask();

        if ($lastRun !== null && str_ends_with((string) $lastRun->prompt, "\n\nContinue.") && $lastRun->getKey() === ThreadTurns::activeTurn($thread)?->getKey()) {
            return $lastRun;
        }

        if ($head === null || $lastRun?->getAttribute('turn_state') !== TurnState::StoppedByGuard) {
            throw ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_CONTINUE, 'There is nothing to continue.');
        }

        return $this->startAfter($thread, $lastRun, $head, $user, 'Continue.', 'Continue.');
    }

    /**
     * Starts a turn that goes on after a request that failed once the work was done. A recording is recorded again. A
     * request Claude never read goes along with its files, because the session does not hold it. A turn for an event on
     * a pull request stays one, so the same work follows it, and pinned notes go out as notes again.
     *
     * Without a `$user` nobody pressed a button and Yak goes on by itself: the new turn keeps the driver and the
     * requester of the failed one.
     *
     * @throws ThreadActionRefused
     */
    public function retryFailedRequest(Thread $thread, TaskRun $failedRun, ?User $user): TaskRun
    {
        $driver = $user ?? $failedRun->driver;
        $head = $thread->headTask() ?? throw ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_CONTINUE, 'There is nothing to continue.');
        $recordingIntent = app(WalkthroughTurn::class)->recordingIntent($failedRun);

        if ($recordingIntent === 'record_walkthrough_and_open_pr' && $user !== null) {
            app(OpenPullRequest::class)->assertMayPublish($thread, $user);
        }

        // Whoever presses Retry vouches for no text of others, so the request stays that of its author: that decides whose
        // accounts the turn may use, and whether connections are on.
        $speaker = TurnRequester::of($failedRun);
        // Text that Yak wrote has nobody, also when the turn stored where it came from.
        $speaker = $speaker->user === null && in_array($speaker->source, PendingSteeringMessage::YAK_SOURCES, true) ? TurnSpeaker::nobody() : $speaker;

        // Yak's own text goes on with the work of the author of the brief, or of who started a main thread. When somebody
        // else wrote into the failed turn, Claude still knows their words, so the new turn works for nobody.
        $workFor = $speaker->isNobody() ? ($thread->isChild() ? ActiveRequester::ofSubThread($thread) : PullRequestAuthor::forThread($thread)) : null;

        $writer = $speaker->isNobody() ? ActiveRequester::writerOf($failedRun, $workFor) : null;

        // A reply to background agents has a writer too: the person whose turn started them.
        if ($speaker->isNobody() && $writer?->id !== $workFor?->id) {
            $speaker = TurnSpeaker::betweenThreads($writer);
        }

        // Who presses Retry on the request of somebody else must not put words into a turn with that person's accounts by
        // a comment. Only in a sub-thread does Yak's own text use somebody's accounts.
        $accountsOf = $speaker->user ?? ($thread->isChild() ? $workFor : null);
        $takesCommentsOnlyOf = $accountsOf?->is($driver) === true ? null : $accountsOf;

        // What happens after a turn follows from its kind, so a turn that goes on by itself keeps it, and so does the first
        // turn of a sub-thread, whose work ends in another way than that of a later message.
        $kind = match (true) {
            $failedRun->kind === TaskRunKind::AgentFollowUp => null,
            $user === null, $thread->isChild() && $failedRun->kind === TaskRunKind::Initial, $failedRun->kind === TaskRunKind::RepositoryEvent => $failedRun->kind,
            default => null,
        };

        if ($recordingIntent !== null) {
            return $this->startAfter($thread, $failedRun, $head, $driver, YakPromptBuilder::recordWalkthroughPrompt(skipsFilming: $thread->walkthrough_filming_skipped_at !== null), 'Record a walkthrough', $recordingIntent, queuesAdvance: true, speaker: $user === null ? $speaker : null, kind: $kind, takesCommentsOnlyOf: $user === null ? $takesCommentsOnlyOf : null);
        }

        $noteIds = $this->notes->readyIdsOf($thread, $failedRun);

        // The failed turn gave its notes back, so they go out as a set again: only then does Claude report on each of them.
        if ($noteIds !== [] && $driver !== null) {
            if ((int) $failedRun->getAttribute('assistant_turns') === 0) {
                $this->giveBackWhatWentInFront($thread, $head, $failedRun);
            }

            $this->notes->send($thread, $driver, (string) Str::uuid(), $noteIds);

            return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
        }

        // Marks, replies and the next review go by the turn, so the plan of an address turn goes along with what was fixed.
        $movePlan = function (ThreadTurnMessage $message) use ($failedRun): void {
            ReviewAddressItem::query()->where('task_run_id', $failedRun->id)->update(['task_run_id' => $message->task_run_id]);
            ReviewAddressRound::query()->where('task_run_id', $failedRun->id)->update(['task_run_id' => $message->task_run_id]);
        };
        $isAddressTurn = ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->where('kind', TurnMessageKind::Prompt)->where('intent', ReviewAddressFlow::INTENT_ADDRESS)->exists();
        $intent = $isAddressTurn ? ReviewAddressFlow::INTENT_ADDRESS : null;
        $isRepositoryEvent = $failedRun->kind === TaskRunKind::RepositoryEvent;
        $wasRead = (int) $failedRun->getAttribute('assistant_turns') > 0;

        // An event on a pull request goes along with its text also when Claude read it: that text says what the end of
        // the turn has to do, such as the notice that CI still fails.
        if (blank($failedRun->prompt) || ($wasRead && ! $isRepositoryEvent)) {
            return $this->startAfter($thread, $failedRun, $head, $driver, 'Continue.', 'Continue.', $intent, $movePlan, queuesAdvance: true, speaker: $user === null ? $speaker : null, kind: $kind, takesCommentsOnlyOf: $user === null ? $takesCommentsOnlyOf : null);
        }

        $prompt = ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->where('kind', TurnMessageKind::Prompt)->oldest('id')->first();
        $isConnectionReady = $prompt !== null && ConnectionReadyTurn::isFor($prompt);
        // The key of a connection card leads to the turn that asked for it, which decides whether connections are on. It
        // goes along only when all the text of the failed turn, the latest one here, came from people.
        $cardKey = $isConnectionReady && TurnOrigin::for($thread)->isPerson() ? $prompt->send_key : null;

        return $this->startAfter(
            $thread,
            $failedRun,
            $head,
            $driver,
            'Continue. The last turn ended before you ' . ($wasRead ? 'finished' : 'read') . " its request, which was:\n\n" . SpeakerLine::quoted((string) $failedRun->prompt),
            $speaker->user?->is($driver) === true && ! $isConnectionReady ? 'Continue.' : $prompt?->text,
            $intent,
            function (ThreadTurnMessage $message) use ($thread, $failedRun, $movePlan, $prompt): void {
                $movePlan($message);
                // The page and the end of the turn find a conflict fix by the turn that its row names.
                ThreadRepository::query()->where('thread_id', $thread->id)->where('conflict_fix_run_id', $failedRun->id)->get()
                    ->each(fn (ThreadRepository $row) => app(ConflictFixes::class)->started($row, $thread, TaskRun::query()->findOrFail($message->task_run_id)));
                TaskAttachment::query()->withoutGlobalScopes()
                    ->whereIn('thread_turn_message_id', ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->select('id'))
                    ->update(['thread_turn_message_id' => $message->id]);
                // What Yak put in front of the request, such as a note of CI, is in the text too, so its source goes along.
                ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->where('id', '<', $prompt?->id)->update(['task_run_id' => $message->task_run_id]);
            },
            queuesAdvance: true,
            speaker: $speaker,
            kind: $kind,
            sendKey: $cardKey,
            takesCommentsOnlyOf: $takesCommentsOnlyOf,
        );
    }

    /**
     * Gives back what a turn took along in front of its note set, so the next turn takes it along again: comments become
     * undelivered, and Yak's own notes, such as a CI result with its files, go back to the queue. A message that takes an
     * allowance back is in the queue again since the turn ended.
     */
    private function giveBackWhatWentInFront(Thread $thread, YakTask $head, TaskRun $failedRun): void
    {
        DB::transaction(function () use ($thread, $head, $failedRun): void {
            if (str_starts_with((string) $failedRun->prompt, ThreadTurns::STANDING_INSTRUCTIONS_START)) {
                Thread::query()->whereKey($thread->id)->update(['standing_instructions_delivered_at' => null]);
            }

            ThreadComment::query()->where('delivered_task_run_id', $failedRun->id)->update(['delivered_task_run_id' => null]);

            // Never read out of the prompt: it holds words of other people too, and these notes count as Yak's own.
            foreach ($failedRun->yak_notes ?? [] as $text) {
                PendingSteeringMessage::queueFor($head, $text, 'system');
            }

            $failedRun->update(['yak_notes' => null]);
            $promptId = ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->where('kind', TurnMessageKind::Prompt)->min('id');

            foreach (ThreadTurnMessage::query()->where('task_run_id', $failedRun->id)->where('id', '<', $promptId)->whereIn('source', PendingSteeringMessage::YAK_SOURCES)->orderBy('id')->get() as $row) {
                $queued = PendingSteeringMessage::queueFor($head, (string) $row->text, (string) $row->source);
                TaskAttachment::query()->withoutGlobalScopes()->where('thread_turn_message_id', $row->id)->update(['thread_turn_message_id' => null, 'pending_steering_message_id' => $queued->id, 'context' => TaskAttachment::CONTEXT_STEERING]);
                $row->delete();
            }
        });
    }

    /**
     * @param  (Closure(ThreadTurnMessage): void)|null  $storeAttachments  runs with the new message before the turn goes out
     *
     * @throws ThreadActionRefused
     */
    private function startAfter(Thread $thread, TaskRun $lastRun, YakTask $head, ?User $user, string $prompt, ?string $shownText, ?string $intent = null, ?Closure $storeAttachments = null, bool $queuesAdvance = false, ?TurnSpeaker $speaker = null, ?TaskRunKind $kind = null, ?string $sendKey = null, ?User $takesCommentsOnlyOf = null): TaskRun
    {
        try {
            $speaker ??= $user === null ? TurnSpeaker::nobody() : TurnSpeaker::person($user);

            // The new turn goes on with what the stopped one did, so it lifts no limit of an automation that a person's own request had not lifted.
            if ($speaker->user !== null && TurnRequester::keepsAutomationLimits($lastRun)) {
                $speaker = TurnSpeaker::person($speaker->user, PendingSteeringMessage::AUTOMATION_SOURCE);
            }

            return $this->turns->start($head, $prompt, $user, null, $kind, shownText: $shownText, intent: $intent, storeAttachments: $storeAttachments, sendKey: $sendKey, speaker: $speaker, queuesAdvance: $queuesAdvance, takesCommentsOnlyOf: $takesCommentsOnlyOf);
        } catch (HeldStepWaits) {
            throw HoldAnswerers::refusal($thread, $user);
        } catch (ThreadBusy) {
            throw ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'This thread is already working. Give it a moment.');
        } catch (ThreadNotOwnedByYak) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
        }
    }

    public static function isRestoreQueued(Thread $thread): bool
    {
        return $thread->restore_requested_at !== null
            && $thread->restore_requested_at->greaterThan(now()->subSeconds(self::RESTORE_GUARD_SECONDS));
    }

    /** True for a sub-thread whose first start failed: rebuilding its sandbox would leave its brief unread. */
    public static function hasFailedFirstStart(Thread $thread): bool
    {
        return $thread->isChild() && SubThreadState::failedStarts(collect([$thread]), StackListing::states(collect([$thread]))) !== [];
    }

    /**
     * False when a restore already runs or is queued and nothing was dispatched. The queued record is the
     * thread's `restore_requested_at`, set under the thread row lock, so repeated calls dispatch one job.
     *
     * @throws ThreadActionRefused
     */
    public function retryRestore(Thread $thread, ?User $actor = null): bool
    {
        // A sub-thread whose first start failed has a brief nobody has worked on, so the retry is the start itself.
        if (self::hasFailedFirstStart($thread)) {
            return app(StackActions::class)->rerun($thread, $actor, isPersonRequest: $actor !== null);
        }

        // A research sub-thread has no sandbox of its own: the one to rebuild is its parent's.
        $parent = $thread->isOpen() ? $thread->sandboxParent() : null;

        if ($parent !== null) {
            return $this->retryRestore($parent, $actor);
        }

        $job = ShortLockWait::threadTransaction(function () use ($thread): RetryThreadRestoreJob|bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if (! $locked->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, self::CLOSED_SENTENCE);
            }

            if ($locked->owner_side === ThreadOwnerSide::Device) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
            }

            if ($locked->isSandboxBusy()) {
                return false;
            }

            if (self::isRestoreQueued($locked) || app(ThreadPreviewRestore::class)->isInFlight($locked)) {
                return false;
            }

            $needsRestore = $locked->blocked_reason === ThreadBlockReason::RestoreFailed
                || in_array($locked->sandbox_state, [ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true)
                || ($locked->sandboxServer() !== SandboxReference::LOCAL && $locked->hasUnfinishedRestore());

            if (! $needsRestore) {
                throw ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_RESTORE, 'Nothing needs restoring.');
            }

            $locked->forceFill(['restore_requested_at' => now()->startOfSecond()])->save();

            return new RetryThreadRestoreJob($locked, $locked->restore_requested_at);
        });

        if ($job === false) {
            return false;
        }

        dispatch($job);

        return true;
    }
}
