<?php

namespace App\Services\Threads;

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\MessageDelivery;
use App\Enums\SteeringMode;
use App\Enums\StepHoldAnswer;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\ThreadSnooze;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Devices\ShortLockWait;
use App\Services\FollowUpTaskFactory;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\Reviews\ReviewFixTurn;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a person's message into a thread: starts a turn, steers the running
 * one or queues it. Web and app both come through here.
 */
class ThreadMessageSender
{
    private const DEVICE_SENTENCE = 'Your computer is working on this thread. Hand it back to Yak before sending a message.';

    private const CANNOT_SEND_SENTENCE = 'You cannot send messages to this thread.';

    private const NOT_STARTED_SENTENCE = 'This thread has not started yet. It starts when its repository is set up.';

    public function __construct(private readonly ThreadTurns $turns, private readonly SendKeys $sendKeys) {}

    /**
     * @throws ThreadActionRefused
     */
    public function send(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        if ($input->sendKey === null) {
            return $this->sendAndClearDraft($thread, $user, $input);
        }

        // The stored result is looked up before any check: after /clear the old thread has no tasks, and a repeat must still get the first answer.
        // A repeat never clears the draft again, so a reply typed after the first send stays.
        $stored = $this->sendKeys->once(
            "thread-send-result:{$thread->id}:{$user->id}:{$input->sendKey}",
            fn (): array => $this->sendAndClearDraft($thread, $user, $input)->toArray(),
            // Waking a sandbox can outlast the client's timeout; the message is recorded before that, so a repeat gets the outcome, not a 503.
            fn (): ?array => $thread->tasks()->exists() ? $this->alreadyRecorded($thread, $user, $input->sendKey)?->toArray() : null,
        );

        return ThreadMessageResult::fromArray($stored);
    }

    /**
     * A message typed in the composer is the draft it replaces. A button's message (an intent), a note set and the answer of a question card leave the draft alone.
     */
    private function sendAndClearDraft(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        // Sending can take a while, and the person may type the next reply meanwhile: only the draft from before it goes.
        $draft = ThreadDraft::bodyFor($user, $thread);

        // A writer's reply typed in the composer answers the open held steps when the page showed all of them. The holds close first, and the reply then goes out as the
        // answer: into the running turn whoever started it, or as the next turn. A command is no reply and waits. The
        // answer buttons close the holds themselves.
        $repliedIds = [];
        $replyUuid = (string) Str::uuid();

        if ($input->shownHoldIds !== [] && $input->intent === null && ! $input->isHoldAnswer && ! ClearCommand::matches($input->text) && ! app(SlashCommands::class)->startsWithKnownCommand($thread, $input->text) && HoldAnswerers::canAnswer($thread, $user)) {
            $repliedIds = app(StepHolds::class)->closeOpen($thread, StepHoldAnswer::Replied, $user, $replyUuid, $input->shownHoldIds);
        }

        try {
            $result = $this->sendOnce($thread, $user, $repliedIds === [] ? $input : $input->asHoldAnswer($replyUuid));
        } catch (Throwable $failure) {
            app(StepHolds::class)->reopen($thread, $repliedIds);

            throw $failure;
        }

        // An answer that went out under another message (a retried stopped task, a queued note, a replayed send key) answers
        // nothing: its steps open again, and a button's answer reports a failure so its allowance goes too.
        $boundUuid = $repliedIds !== [] ? $replyUuid : ($input->isHoldAnswer ? $input->answerUuid : null);

        if ($boundUuid !== null && $result->uuid !== $boundUuid) {
            app(StepHolds::class)->reopenBoundTo($thread->id, $boundUuid);

            if ($repliedIds === []) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, 'The answer could not reach Claude. Answer again.');
            }

            $repliedIds = [];
        }

        // The steps count as answered to Claude only once the reply is Started (ThreadDriver); here they only learn its message.
        if ($repliedIds !== [] && $result->uuid !== null) {
            StepHold::query()->whereIn('id', $repliedIds)->update(['reply_message_id' => ThreadTurnMessage::query()->where('uuid', $result->uuid)->value('id')]);
        }

        if ($input->isFromPerson()) {
            app(ThreadIdeas::class)->growAgain($thread);
            // Somebody who writes in a thread wants to see what comes back.
            ThreadSnooze::wake($user, $thread->rootThread()->id);
        }

        if ($input->isFromPerson() && $input->intent === null && $input->noteSet === null && $input->answeredQuestions === null) {
            ThreadDraft::forget($user, $thread, $draft);
            app(ThreadOpenQuestions::class)->answeredInPrompt($thread, $user);
        }

        return $result;
    }

    private function sendOnce(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        if (! app(ThreadAccess::class)->canDrive($user, $thread)) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, self::CANNOT_SEND_SENTENCE);
        }

        // A turn that reaches Claude counts as consent to a held step, so only people who may answer it send while one is
        // open, or while a writer's reply that answered it is still on its way.
        // `/clear` always works: it ends the held steps without sending anything.
        if (! $input->isHoldAnswer && ! ClearCommand::matches($input->text) && StepHold::gateClosedFor($thread->id) && ! HoldAnswerers::canAnswer($thread, $user)) {
            throw HoldAnswerers::refusal($thread, $user);
        }

        if (! $input->isFromPerson()) {
            $this->assertAgentMaySend($thread, $user, $input);
        }

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
        }

        if ($thread->is_legacy && ! $thread->isOpen()) {
            return $this->continueLegacy($thread, $user, $input);
        }

        $reopener = app(ThreadReopener::class);

        if (! $thread->isOpen() && $reopener->replyUntil($thread) !== null) {
            $reopener->reopen($thread, isByReply: true);
            $thread->refresh();
        }

        if (! $thread->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.');
        }

        if (! $thread->hasRepository()) {
            if ($input->queueWithoutRepository && $input->intent === null && ! ClearCommand::matches($input->text) && $thread->headTask()?->status !== TaskStatus::Cancelled) {
                return $this->queueUntilRepository($thread, $user, $input);
            }

            throw ThreadActionRefused::because(ThreadActionRefused::NO_REPOSITORY, ThreadActionRefused::NO_REPOSITORY_SENTENCE);
        }

        // A thread that has run before keeps its conversation: the message is queued and runs once the repository is ready.
        $isRepositoryBlocked = in_array($thread->blocked_reason, [ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed], true);

        if ($isRepositoryBlocked && ! $thread->runs()->exists()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, self::NOT_STARTED_SENTENCE, ['reason' => $thread->blocked_reason->value]);
        }

        // Recording and then opening the PR publishes a private conversation, so it needs the same acknowledgement as Open PR.
        if ($input->intent === 'record_walkthrough_and_open_pr') {
            app(OpenPullRequest::class)->assertMayPublish($thread, $user);
            ThreadPublishGuard::assertAcknowledged($thread, $input->acknowledgedPrivatePublish);
            ThreadPublishGuard::acknowledge($thread);
        }

        $head = $input->intent === null && $input->noteSet === null && ! ClearCommand::matches($input->text) ? $thread->headTask() : null;

        if ($head !== null && StoppedTaskReplies::appliesTo($head)) {
            return $this->replyToStoppedTask($head, $user, $input);
        }

        return $this->deliver($thread, $user, $input);
    }

    /**
     * A message of Claude ends no held step with `/clear`, and does not start work again that stopped or that ended before
     * threads: that becomes a new request, in which nothing would tell its words from a person's.
     *
     * @throws ThreadActionRefused
     */
    private function assertAgentMaySend(Thread $thread, User $user, ThreadMessageInput $input): void
    {
        if (ClearCommand::matches($input->text) && StepHold::gateClosedFor($thread->id)) {
            throw HoldAnswerers::refusal($thread, $user);
        }

        $head = $thread->headTask();

        if ($thread->isOpen() ? $head !== null && $input->intent === null && StoppedTaskReplies::appliesTo($head) : $thread->is_legacy) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, 'This work stopped. A person starts it again from the thread page.');
        }
    }

    /**
     * A message to a thread that waits for its repository is kept and goes out with the first prompt once work starts.
     */
    private function queueUntilRepository(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        try {
            $message = $this->turns->steer($thread, $input->text, $user, $input->model, $input->storeAttachments, $input->source, $input->sendKey, true, $input->effort, answeredQuestions: $input->answeredQuestions);
        } catch (ThreadNotOwnedByYak) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
        }

        return new ThreadMessageResult('queued', $message->uuid, null);
    }

    /**
     * A message to a thread whose head task stopped retries that task with the message as a note, as a reply on the old task page did.
     */
    private function replyToStoppedTask(YakTask $head, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        $storeAttachments = $input->storeAttachments;
        $sentence = app(StoppedTaskReplies::class)->handle(
            $head,
            $input->text,
            'dashboard',
            authorName: $user->name,
            afterNoteQueued: $storeAttachments === null ? null : fn (PendingSteeringMessage $note): mixed => $storeAttachments($note),
            authorUserId: $user->id,
            answeredQuestions: $input->answeredQuestions,
        );

        return new ThreadMessageResult('sent', null, null, $sentence);
    }

    /**
     * A message to work from before threads continues it the way a follow-up
     * on the old task did, in a new thread that continues from this one.
     */
    private function continueLegacy(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        $access = app(ThreadAccess::class);
        $continuing = Thread::query()->withoutVisibilityScope()->where('continued_from_thread_id', $thread->id)->latest('id')->first();

        if ($continuing !== null && ! $access->canDrive($user, $continuing)) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, self::CANNOT_SEND_SENTENCE);
        }

        if ($continuing?->isOpen() === true) {
            return new ThreadMessageResult($this->sendOnce($continuing, $user, $input)->status, null, $continuing->public_id);
        }

        $root = YakTask::query()->withoutGlobalScopes()->find($thread->legacy_root_task_id)
            ?? throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.');
        $head = YakTask::headOf($root->conversation()) ?? $root;
        $headThread = $head->thread_id === null || $head->thread_id === $thread->id
            ? null
            : Thread::query()->withoutVisibilityScope()->find($head->thread_id);

        if ($headThread !== null && ! $access->canDrive($user, $headThread)) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, self::CANNOT_SEND_SENTENCE);
        }

        $closedMessage = $head->mode === TaskMode::Research ? 'This conversation is closed.' : 'This PR is no longer open for changes.';
        $stored = $input->storeAttachments === null ? null : ($input->storeAttachments)(new PendingSteeringMessage);
        $attachments = $stored instanceof Collection ? $stored : collect();
        $child = app(FollowUpTaskFactory::class)->create($head, $input->text, 'dashboard', authorName: $user->name, attachments: $attachments, replier: $user);

        if ($child === null) {
            $attachments->each->delete();

            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, $closedMessage);
        }

        // The worker's `forTask` opens the thread when this one cannot, so a failure here never loses the sent follow-up.
        try {
            $threadId = app(ThreadFactory::class)->forTask($child)->public_id;
        } catch (Throwable $exception) {
            report($exception);
            $threadId = $thread->public_id;
        }

        return new ThreadMessageResult('sent', null, $threadId);
    }

    private function deliver(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        $task = $thread->headTask() ?? throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, self::NOT_STARTED_SENTENCE, ['reason' => 'no_task']);
        $activeTurn = ThreadTurns::activeTurn($thread);
        $isRunning = $activeTurn !== null;

        if ($input->sendKey !== null && ($replayed = $this->alreadyRecorded($thread, $user, $input->sendKey)) !== null) {
            return $replayed;
        }

        try {
            if (ClearCommand::matches($input->text)) {
                if ($isRunning) {
                    throw ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'Stop the running turn before clearing.');
                }

                return new ThreadMessageResult('sent', null, ClearCommand::apply($thread, $task)->public_id);
            }

            if ($input->intent !== null && $isRunning && ! $input->isHoldAnswer) {
                throw ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'Yak is already working on this thread.');
            }

            // The question of a parked turn is a person's to answer, so the message waits behind it.
            if (! $input->isFromPerson() && $task->status === TaskStatus::AwaitingClarification && ! $isRunning) {
                return new ThreadMessageResult('queued', $this->turns->steer($thread, $input->text, $user, $input->model, null, $input->source, $input->sendKey, true, $input->effort, intent: $input->intent)->uuid, null);
            }

            if (! $isRunning) {
                $prompt = match ($input->intent) {
                    'add_preview_manifest' => YakPromptBuilder::previewSetupPrompt('missing'),
                    'fix_preview' => YakPromptBuilder::previewSetupPrompt('failing'),
                    WalkthroughTurn::INTENTS[0], WalkthroughTurn::INTENTS[1] => YakPromptBuilder::recordWalkthroughPrompt(),
                    default => $input->prompt ?? $input->text,
                };

                if (! $input->isHoldAnswer && in_array($input->intent, WalkthroughTurn::INTENTS, true)) {
                    app(WalkthroughTurn::class)->forgetSkip($thread);
                }

                try {
                    $run = $this->turns->start(
                        // An answer continues the work of the turn that held the step, never a task whose own job has yet to start it.
                        $input->isHoldAnswer ? (TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()->task ?? $task) : $task,
                        $prompt,
                        $user,
                        $input->model,
                        shownText: $input->text,
                        intent: $input->intent,
                        storeAttachments: $input->storeAttachments,
                        sendKey: $input->sendKey,
                        answersQuestion: $input->isFromPerson() && $input->intent === null && $input->noteSet === null,
                        effort: $input->effort,
                        answeredQuestions: $input->answeredQuestions,
                        speaker: TurnSpeaker::person($user, $input->source),
                        noteSet: $input->noteSet,
                        queuesAdvance: true,
                        answerUuid: $input->answerUuid,
                    );
                } catch (ThreadBusy $busy) {
                    // Another message won the start a moment ago, or a held step waits: this one waits as its own request. A button's
                    // message cannot wait, and neither can an answer to a held step: it opens the steps again and the person sends it again.
                    if ($input->intent !== null || $input->isHoldAnswer) {
                        throw $busy;
                    }

                    $message = $this->turns->steer($thread, $input->text, $user, $input->model, $input->storeAttachments, $input->source, $input->sendKey, true, $input->effort, noteSet: $input->noteSet, answeredQuestions: $input->answeredQuestions, intent: $input->intent);

                    return new ThreadMessageResult('queued', $message->uuid, null);
                }

                return new ThreadMessageResult('sent', rescue(fn () => $run->prompt_uuid, null, false), null);
            }

            // Only the person Claude works for steers and answers its questions; anyone else's message waits as its own request.
            $mayRedirect = $input->isHoldAnswer || TurnRequester::mayRedirect($activeTurn, $user);
            $walkthrough = app(WalkthroughTurn::class);
            $isRecording = $walkthrough->isRecording($activeTurn);
            $isFixTurn = ReviewLoop::isFixTurn($activeTurn);

            if ($mayRedirect && $input->isFromPerson() && ! $input->isHoldAnswer && $input->intent === null && $input->noteSet === null && $this->answersLiveQuestion($task, $user, $input->text)) {
                return $this->sendAttachmentsAfterAnswer($thread, $user, $input);
            }

            // A held step's answer always reaches the turn that waits on it.
            $waitsForOwnTurn = ! $input->isHoldAnswer && ($isRecording || $isFixTurn || ! $mayRedirect || $input->delivery === MessageDelivery::AfterTurn || app(SlashCommands::class)->startsWithKnownCommand($thread, $input->text));

            $message = $this->turns->steer(
                $thread,
                $input->text,
                $user,
                $input->model,
                $input->storeAttachments,
                $input->source,
                $input->sendKey,
                // A slash command runs as its own turn: the steering preamble in front of it would stop Claude seeing the slash.
                $waitsForOwnTurn,
                $input->effort,
                noteSet: $input->noteSet,
                answeredQuestions: $input->answeredQuestions,
                intent: $input->intent,
                // An answer keeps the uuid its steps are bound to, so the gate lets it, and nothing else, through.
                uuid: $input->answerUuid,
                // A message sent while the turn is still being prepared is stored with that turn and joins it once it starts.
                joinsTaskRunId: ! $waitsForOwnTurn && $input->noteSet === null && in_array($activeTurn->getAttribute('turn_state'), ThreadTurns::WAITING_STATES, true) ? $activeTurn->id : null,
            );

            // A fix turn finishes its item and ends; the message runs next, and the loop goes on after it.
            if ($isFixTurn && ! $input->isHoldAnswer) {
                app(ReviewFixTurn::class)->askToFinish($thread, $activeTurn);
            }

            // The recording gives way to a person: it stops, and the request starts its own turn.
            if ($isRecording && ! $input->isHoldAnswer) {
                $walkthrough->giveWay($thread);
            }

            return new ThreadMessageResult($message->mode === SteeringMode::Steer ? 'sent' : 'queued', $message->uuid, null);
        } catch (HeldStepWaits) {
            throw HoldAnswerers::refusal($thread, $user);
        } catch (ThreadBusy) {
            throw ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'This thread is already starting a turn. Give it a moment.');
        } catch (ThreadNotOwnedByYak) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, self::DEVICE_SENTENCE);
        }
    }

    /**
     * The answer has no room for files, so they follow it as a steering message. One that cannot be delivered
     * right away is queued for the next prompt, and the result says so.
     */
    private function sendAttachmentsAfterAnswer(Thread $thread, User $user, ThreadMessageInput $input): ThreadMessageResult
    {
        if (! $input->hasAttachments || $input->storeAttachments === null) {
            return new ThreadMessageResult('sent', null, null);
        }

        $message = $this->turns->steer($thread, 'The files that go with my answer: ' . $input->text, $user, $input->model, $input->storeAttachments, 'thread', null, false, $input->effort);

        $isSent = $message->mode === SteeringMode::Steer;

        return new ThreadMessageResult($isSent ? 'sent' : 'queued', $message->uuid, null, $isSent ? null : 'Your files go to Yak with the next message.');
    }

    /**
     * A message typed while Claude waits on its question is the answer, not a steer.
     */
    private function answersLiveQuestion(YakTask $task, User $user, string $text): bool
    {
        if (! ThreadLiveQuestions::isOpen($task) || trim($text) === '') {
            return false;
        }

        $isAnswered = ShortLockWait::transaction(function () use ($task, $user, $text): bool {
            $locked = YakTask::query()->whereKey($task->id)->lockForUpdate()->first();

            return $locked !== null && app(ThreadLiveQuestions::class)->reply($locked, $text, $user->name, $user);
        }, fn (): ThreadActionRefused => new ThreadActionRefused('unavailable', QueuedMessages::BUSY_SENTENCE, [], 503));

        // Recorded once the task row lock is released: starting a turn locks the thread row before the task row.
        if ($isAnswered && $task->thread instanceof Thread) {
            app(ThreadParticipants::class)->recordQuietly($task->thread, $user);
        }

        return $isAnswered;
    }

    /**
     * The result of a message this person's send key already recorded, so a repeat after the key's cache entry or lock is gone does not act twice.
     */
    private function alreadyRecorded(Thread $thread, User $user, string $sendKey): ?ThreadMessageResult
    {
        $queued = PendingSteeringMessage::query()
            ->where('root_task_id', $thread->messagesRootTask()->id)
            ->where('send_key', $sendKey)
            ->where('author_user_id', $user->id)
            ->first();

        if ($queued !== null) {
            return new ThreadMessageResult($queued->mode === SteeringMode::Steer ? 'sent' : 'queued', $queued->uuid, null);
        }

        $drained = DB::table('drained_send_keys')
            ->where('root_task_id', $thread->messagesRootTask()->id)
            ->where('send_key', $sendKey)
            ->where('author_user_id', $user->id)
            ->first();

        if ($drained !== null) {
            return new ThreadMessageResult('sent', $drained->message_uuid, null);
        }

        $prompt = ThreadTurnMessage::query()
            ->where('send_key', $sendKey)
            ->where('kind', TurnMessageKind::Prompt)
            ->whereIn('task_run_id', TaskRun::query()->where('thread_id', $thread->id)->where('driver_user_id', $user->id)->select('id'))
            ->first();

        return $prompt === null ? null : new ThreadMessageResult('sent', $prompt->uuid, null);
    }
}
