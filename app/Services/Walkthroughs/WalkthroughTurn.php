<?php

namespace App\Services\Walkthroughs;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadPageData;
use App\Jobs\RecordThreadStatesJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\Stacks\StackProgress;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadSteps;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Throwable;

/**
 * The turn that records the walkthrough after the pull request is open. The coding turn only asks for it
 * (`request_walkthrough`). The recording gives way to people: a message that arrives while it runs interrupts it
 * without pausing the queue, and it starts again once the queue is empty, twice at most.
 */
class WalkthroughTurn
{
    /** The source of the recording turn's prompt, with the intent it marks the turn Yak started; it speaks for nobody. */
    public const SOURCE = 'system';

    public const INTENT = 'record_walkthrough';

    /** The intents of a recording turn, whoever started it: Yak after the pull request, or a person's button. */
    public const INTENTS = ['record_walkthrough', 'record_walkthrough_and_open_pr'];

    public const MAX_INTERRUPTIONS = 2;

    /** The step a recording films in, as its prompt names it. */
    public const FILM_STEP = 'Film the walkthrough';

    /** The step that takes its place once the filming is skipped. */
    public const SCREENSHOT_STEP = 'Take the screenshots';

    /** Marks Yak's message to the running recording that a person skipped the filming; the conversation does not show it. */
    public const SKIP_INTENT = 'skip_filming';

    /** The status line a recording ends on when its checks still fail after the fix rounds; nothing was filmed. */
    private const CHECKS_FAILED_LINE = '/^[\s>*_#-]*(?:\p{So}\s*)?Visual capture:\s*failed\b/imu';

    /** What the thread list says under "Failed" for such a recording. */
    public const CHECKS_FAILED_DETAIL = 'Walkthrough checks still fail';

    /**
     * The agent asked for a recording, which starts with all its tries; asking again while one is open changes nothing.
     */
    public function request(Thread $thread): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->whereNull('walkthrough_requested_at')->update(['walkthrough_requested_at' => now(), 'walkthrough_interruptions' => 0, 'walkthrough_filming_skipped_at' => null]);
    }

    /**
     * Starts the recording when one is asked for and the pull request is open, the thread is quiet and the
     * thread is not part of a joint test. Called again after every turn, so a recording that gave way starts later.
     */
    public function startAfterPullRequest(Thread $thread): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($thread->id);

        if ($thread === null || $thread->walkthrough_requested_at === null || ! $thread->isOpen() || ThreadPageData::pullRequest($thread) === null) {
            return;
        }

        if ($this->isPartOfJointTest($thread)) {
            $this->giveUp($thread);

            return;
        }

        if ($thread->walkthrough_interruptions >= self::MAX_INTERRUPTIONS) {
            $this->giveUp($thread);

            return;
        }

        // The recording gives way to the review loop; the loop starts it when it ends or stops.
        if (app(ReviewLoop::class)->isActive($thread)) {
            return;
        }

        if (ThreadTurns::activeTurn($thread) !== null || PendingSteeringMessage::queuedRequestsFor($thread)->reorder()->exists()) {
            return;
        }

        $task = $thread->headTask();

        if ($task === null) {
            return;
        }

        try {
            $run = app(ThreadTurns::class)->start(
                $task,
                YakPromptBuilder::recordWalkthroughPrompt(skipsFilming: $thread->walkthrough_filming_skipped_at !== null),
                null,
                null,
                shownText: 'Record a walkthrough',
                intent: self::INTENT,
                speaker: TurnSpeaker::nobody(),
            );

            ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->update(['source' => self::SOURCE]);
        } catch (ThreadBusy|ThreadActionRefused) {
            // Another turn won the thread a moment ago; the next turn's end tries again.
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether the turn is the recording one.
     */
    public function isRecording(?TaskRun $run): bool
    {
        return $run !== null && ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->where('source', self::SOURCE)
            ->where('intent', self::INTENT)
            ->exists();
    }

    /**
     * Whether the turn is a recording turn of any starter, by its intent. The export is handed over for every one.
     */
    public function isRecordingTurn(?TaskRun $run): bool
    {
        return $run !== null && ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->whereIn('intent', self::INTENTS)
            ->exists();
    }

    /**
     * The intent of the recording turn, or null for any other turn. A question that turn asks keeps it, so a late answer
     * continues the recording.
     */
    public function recordingIntent(?TaskRun $run): ?string
    {
        return $run === null ? null : ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->whereIn('intent', self::INTENTS)
            ->value('intent');
    }

    /**
     * The intent of the turn that carries the answer to steps held in a recording, or null for any other answer. It
     * carries the recording on, never its pull request step: the person answering may not be allowed to publish.
     */
    public function intentAfterHold(string $answerUuid): ?string
    {
        $runIds = StepHold::query()->where('reply_message_uuid', $answerUuid)->whereNotNull('task_run_id')->select('task_run_id');

        return TaskRun::query()->whereIn('id', $runIds)->get()->contains(fn (TaskRun $run): bool => $this->isRecordingTurn($run)) ? self::INTENT : null;
    }

    /**
     * A person's message is waiting while the recording runs: the recording stops, the queue keeps running and the
     * message starts its own turn.
     */
    public function giveWay(Thread $thread): void
    {
        $run = ThreadTurns::activeTurn($thread);

        if ($run === null || ! $this->isRecording($run)) {
            return;
        }

        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->increment('walkthrough_interruptions');

        app(ThreadTurns::class)->stop($thread, pausesQueue: false, keepsRecording: true);

        try {
            app(QueuedMessageRunner::class)->afterTurn($run->refresh(), startAfterAnyTurn: true);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The recording in progress finishes its checks and fixes, then takes screenshots without a video. The choice stays
     * on the thread, so a recording that gave way to a message keeps it when it starts again.
     */
    public function skipFilming(Thread $thread): void
    {
        $run = ThreadTurns::activeTurn($thread);

        if ($run === null || ! $this->isRecordingTurn($run)) {
            throw ThreadActionRefused::because(ThreadActionRefused::NOT_RECORDING, 'The recording has already ended.');
        }

        if (self::isFilming($thread)) {
            throw ThreadActionRefused::because(ThreadActionRefused::FILMING_STARTED, 'Filming has already started. Use Stop to end it.');
        }

        // Only the first of two clicks at the same time tells the recording.
        if (Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->whereNull('walkthrough_filming_skipped_at')->update(['walkthrough_filming_skipped_at' => now()]) === 0) {
            return;
        }

        $turns = app(ThreadTurns::class);

        // A turn that still waits reads it in its prompt, whichever runner it starts on.
        if ($turns->appendToWaitingPrompt($run, YakPromptBuilder::skipFilmingPrompt())) {
            ThreadPageRevision::bump($thread->id);

            return;
        }

        $message = $turns->steer($thread, YakPromptBuilder::skipFilmingPrompt(), null, null, intent: self::SKIP_INTENT);

        // A recording that did not take it in would film anyway.
        if ($message->mode === SteeringMode::Queue) {
            $message->withdraw();
            $this->forgetSkip($thread);

            throw ThreadActionRefused::because(ThreadActionRefused::NOT_RECORDING, 'Yak could not take that in right now. Try again, or use Stop.');
        }

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * A new recording films again, whatever was chosen for the one before it.
     */
    public function forgetSkip(Thread $thread): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->update(['walkthrough_filming_skipped_at' => null]);
    }

    /**
     * Whether the recording in progress has come to its last step, the filming. A customized prompt can name that step
     * otherwise, so without a step of the known name the last one counts.
     */
    public static function isFilming(Thread $thread): bool
    {
        $steps = $thread->steps ?? [];
        $filming = array_find($steps, fn (array $step): bool => self::isFilmStep($step['title'])) ?? array_last($steps);

        return $filming !== null && $filming['state'] !== 'pending';
    }

    public static function isFilmStep(string $title): bool
    {
        return strcasecmp($title, self::FILM_STEP) === 0;
    }

    /**
     * Whether the turn is a recording that was stopped and does not start again, unlike one that gave way to a message.
     */
    public function isStoppedForGood(TaskRun $run): bool
    {
        return $run->turn_state === TurnState::Interrupted
            && $this->isRecordingTurn($run)
            && Thread::query()->withoutGlobalScopes()->whereKey($run->thread_id)->whereNull('walkthrough_requested_at')->exists();
    }

    /**
     * No video comes from a recording that was stopped; a finished one from before stays in the pull request.
     */
    public function afterStop(Thread $thread): void
    {
        $this->finish($thread);
    }

    /**
     * Runs when a turn has been finished: a finished recording is done, any other turn is a chance to record.
     */
    public function afterTurn(Thread $thread, TaskRun $run): void
    {
        // Every recording turn, whoever started it, keeps its own checks and can end on the failed line.
        if ($this->isRecordingTurn($run)) {
            $this->clearSteps($thread, $run);

            if ($run->turn_state === TurnState::Completed) {
                $this->markChecksFailed($run);
            }
        }

        // Without a video, a recording a person started also has a promise in the pull request to take back.
        if ($this->isRecording($run) || ($thread->walkthrough_filming_skipped_at !== null && $this->isRecordingTurn($run))) {
            // A recording that gave way (interrupted) tries again later; one that failed or hit a guard does not loop.
            if ($run->turn_state === TurnState::Completed) {
                $this->finish($thread);
            } elseif (in_array($run->turn_state, [TurnState::Failed, TurnState::StoppedByGuard], true)) {
                $this->giveUp($thread);
            }

            return;
        }

        $this->startAfterPullRequest($thread);
    }

    /**
     * The list of checks belongs to the recording that wrote it. A turn that already started writes its own list.
     */
    public function clearSteps(Thread $thread, TaskRun $run): void
    {
        if ($this->isRecordingTurn($run) && ThreadTurns::activeTurn($thread) === null) {
            app(ThreadSteps::class)->replace($thread, []);
        }
    }

    /**
     * Whether the recording stopped because its checks still failed after the fix rounds. Such a turn counts as a
     * failed request, so the thread reads as needing attention.
     */
    public static function hasFailedChecks(?TaskRun $run): bool
    {
        return $run !== null && is_array($run->last_result_event) && ($run->last_result_event['walkthrough_checks_failed'] ?? false) === true;
    }

    /**
     * When the turn's closing line says `Visual capture: failed`, the result carries a marker, which the thread
     * state reads as a failed request. The marker is no error line, so the task ends as it does for any recording. True when the checks failed.
     */
    public function markChecksFailed(TaskRun $run): bool
    {
        $event = $run->last_result_event;

        if (! is_array($event)) {
            return false;
        }

        if (($event['walkthrough_checks_failed'] ?? false) === true) {
            return true;
        }

        if (preg_match(self::CHECKS_FAILED_LINE, (string) ($event['result'] ?? '')) !== 1) {
            return false;
        }

        $run->forceFill(['last_result_event' => [...$event, 'walkthrough_checks_failed' => true]])->save();

        if ($run->thread_id !== null) {
            RecordThreadStatesJob::dispatchFor($run->thread_id);
        }

        return true;
    }

    private function finish(Thread $thread): void
    {
        $task = $thread->pullRequestTask();

        if ($task !== null && ! app(PullRequestBodyBuilder::class)->hasRenderableCapture($task)) {
            $this->giveUp($thread);

            return;
        }

        $this->settle($thread);
    }

    /**
     * No recording is due any more, which may be the last thing a stack waited for.
     */
    private function settle(Thread $thread): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->update(['walkthrough_requested_at' => null]);
        app(StackProgress::class)->check($thread->id);
    }

    private function isPartOfJointTest(Thread $thread): bool
    {
        return $thread->planPart?->plan?->needs_joint_test === true;
    }

    /**
     * No recording will come: the pull request section says so instead of promising a video.
     */
    private function giveUp(Thread $thread): void
    {
        $this->settle($thread);

        $row = $thread->repositories()->whereNotNull('pull_request_number')->first();
        $task = $thread->pullRequestTask();

        if ($row === null || $task === null) {
            return;
        }

        try {
            app(PullRequestBodyUpdater::class)->setWalkthroughUnavailable(Repository::githubNameFor($row->repo), (int) $row->pull_request_number, $task);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
