<?php

namespace App\Services\Threads;

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Prompts\ProjectRules;
use App\Services\CoOwner\OutsideText;
use App\Services\CoOwner\PushHold;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\Holds\HoldAnswerers;

/**
 * Hands a steering message to the thread's running turn. The message keeps its
 * uuid, which the driver follows through the runner's lifecycle lines.
 */
class SteeringDelivery
{
    public function __construct(private readonly ThreadCommands $commands) {}

    /**
     * False when no turn is running on a ready runner or the message is already
     * sent; true when a new prompt drained it; the message then stays queued.
     */
    public function deliver(Thread $thread, PendingSteeringMessage $message): bool
    {
        return ShortLockWait::threadTransaction(function () use ($thread, $message): bool {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $run = ThreadTurns::runningTurn($locked);

            if ($run === null || ! in_array($locked->runner_state, [RunnerState::Idle, RunnerState::Busy], true)) {
                return false;
            }

            // A thread that lost its private access reads nothing more; the message stays queued.
            if ($locked->lostPrivateAccess()) {
                return false;
            }

            // While a step is held, or its answer has not reached Claude, only that answer reaches the agent, and only while
            // its author may still answer; every other message stays queued.
            $uuid = (string) $message->uuid;
            $boundUuid = StepHold::isBoundTo($uuid) && HoldAnswerers::keepsAnswer($locked, $uuid, $message->author_user_id) ? $uuid : null;

            if (StepHold::gateClosedFor($locked->id, $boundUuid) && ! HoldAnswerers::narrowsPermission($locked, $message->intent, $message->author_user_id)) {
                return false;
            }

            // The tokens in the sandbox still push for the people who asked so far. This message waits for the next turn, which
            // takes them back first.
            $isYaksOwn = $message->author_user_id === null && in_array($message->source, [...PendingSteeringMessage::YAK_SOURCES, PendingSteeringMessage::STACK_SOURCE], true);

            // A text that no person wrote here can pass on what an outsider wrote, also when it carries the name of a person.
            $hold = app(PushHold::class);
            $canCarryOutsideText = in_array($message->source, OutsideText::NOT_WRITTEN_HERE, true);

            if ($boundUuid === null && (($canCarryOutsideText && $hold->waitsForTokens($locked))
                || (! $isYaksOwn && $hold->startsWith($locked, $message->author_user_id === null ? null : User::query()->find($message->author_user_id))))) {
                return false;
            }

            // A new prompt may have drained this message between the insert and the lock; it was already sent.
            if (! PendingSteeringMessage::query()->whereKey($message->id)->lockForUpdate()->exists()) {
                return true;
            }

            if (ThreadTurnMessage::query()->where('uuid', $uuid)->exists()) {
                return true;
            }

            // Only the person Claude works for may switch the model or effort of its turn.
            $isExplicitChoice = $message->model !== null || $message->effort !== null;
            $mayChangeModel = $isExplicitChoice && TurnRequester::mayRedirectAs($run, $message->author_user_id);

            if ($mayChangeModel && $message->model !== null && $message->model !== $locked->runner_model) {
                $this->commands->setModel($locked, $message->model);
                $locked->forceFill(['model' => $message->model])->save();
            }

            if ($mayChangeModel && $message->effort !== $locked->runner_effort) {
                $this->commands->setEffort($locked, $message->effort);
                $locked->forceFill(['effort' => $message->effort])->save();
            }

            // The thread row is locked above, so recording the author cannot take locks in another order. It is
            // recorded before the command goes out, so a sent steer always has its author as a participant.
            app(ThreadParticipants::class)->record($locked, $message->author_user_id === null ? null : User::query()->find($message->author_user_id));

            $projectNews = ProjectRules::update($locked, isMidTurn: true);
            $this->commands->steer($locked, $uuid, ($projectNews === null ? '' : "{$projectNews}\n\n") . SteeringText::for($locked, $message));

            if ($projectNews !== null) {
                $locked->save();
            }

            ThreadTurnMessage::query()->create([
                'task_run_id' => $run->id,
                'uuid' => $uuid,
                'kind' => TurnMessageKind::Steer,
                'state' => TurnMessageState::Sent,
                'text' => $message->text,
                'pending_steering_message_id' => $message->id,
                'send_key' => $message->send_key,
                'intent' => $message->intent,
                'answered_questions' => $message->answered_questions,
                ...$message->conversationAuthor(),
            ]);
            ThreadTurns::trackUuid($run, $uuid);

            $message->forceFill(['mode' => SteeringMode::Steer])->save();
            ThreadShowChanged::publish($locked->id);

            return true;
        });
    }
}
