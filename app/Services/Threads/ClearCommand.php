<?php

namespace App\Services\Threads;

use App\Enums\DecisionState;
use App\Enums\RunnerState;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\Holds\StepHolds;

/**
 * `/clear` as a whole message ends the conversation's context without ending
 * the conversation: the task moves to a new thread that links back to the old
 * one, which stays open and unchanged. Requests that wait carry over to the new thread.
 */
class ClearCommand
{
    public static function matches(string $text): bool
    {
        return trim($text) === '/clear';
    }

    public const string DECISION_OPEN_SENTENCE = 'A decision is waiting for an answer. Answer or withdraw it before you clear.';

    /**
     * Whether a decision still waits for an answer; clearing would leave it with no conversation to apply to.
     */
    public static function isBlockedByDecision(Thread $thread): bool
    {
        return ThreadDecisions::openFor($thread)?->state === DecisionState::Open;
    }

    /**
     * @throws ThreadActionRefused while a decision waits for an answer
     */
    public static function apply(Thread $previous, YakTask $task): Thread
    {
        if (self::isBlockedByDecision($previous)) {
            throw ThreadActionRefused::because(ThreadActionRefused::DECISION_OPEN, self::DECISION_OPEN_SENTENCE);
        }

        // An answer to a held step speaks to the old session only: it ends with that session instead of moving on.
        PendingSteeringMessage::queuedRequestsFor($previous)->whereNotNull('answers_hold_ids')->get()->each(fn (PendingSteeringMessage $answer) => $answer->withdraw());

        $thread = app(ThreadFactory::class)->continuing($previous, $task);

        // The old conversation drops its Claude session, so no later message reaches the session that saw the held steps;
        // they end without an answer. The flag comes first: a turn that starts after it never resumes that session, and
        // kills a runner that outlived the kill below.
        $previous->forceFill(['fresh_session_pending' => true])->save();
        app(StepHolds::class)->endFor($previous, endsUnsent: true);

        if ($previous->runner_state !== RunnerState::None) {
            rescue(fn () => app(ThreadCommands::class)->kill($previous));
        }

        // The waiting requests moved with the conversation; the new thread runs the first one.
        app(QueuedMessageRunner::class)->startNext($thread);

        return $thread;
    }
}
