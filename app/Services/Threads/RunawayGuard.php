<?php

namespace App\Services\Threads;

use App\Models\TaskRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Decides whether a running turn has gone on too long. A turn has no budget;
 * it is bounded by its wall-clock time and, when Yak started it on its own
 * (an automation, a Sentry alert, a flaky test, a CI failure, a preview repair), by its assistant turn count.
 * A one-shot run outside a thread (setup, research, a review) keeps the turn limit.
 * A turn a person started or sent a message into has no turn limit.
 */
class RunawayGuard
{
    public const ASSISTANT_TURNS = 'assistant_turns';

    public const WALL_CLOCK = 'wall_clock';

    /** Task sources of work Yak starts by itself, without a person asking. */
    public const SELF_STARTED_SOURCES = ['sentry', 'flaky-test', 'ci-failure', 'preview-repair', 'tune-pr-reviews'];

    public function check(TaskRun $run, CarbonImmutable $now, int $assistantTurns): ?string
    {
        // Time spent waiting on Claude's questions does not count towards the wall clock; the step limit always applies.
        $now = $now->subSeconds(ThreadLiveQuestions::waitedSeconds($run, $now));

        if (self::hasTurnLimit($run) && $assistantTurns >= self::turnLimit($run)) {
            return self::ASSISTANT_TURNS;
        }

        $turnStartedAt = $run->agent_started_at ?? $run->getAttribute('started_at');

        if ($turnStartedAt instanceof CarbonInterface
            && $turnStartedAt->diffInMinutes($now, true) >= (int) config('yak.threads.turn_wall_clock_minutes')) {
            return self::WALL_CLOCK;
        }

        return null;
    }

    public static function hasTurnLimit(TaskRun $run): bool
    {
        if ($run->thread_id === null) {
            return true;
        }

        return TurnRequester::isAutomationTurn($run)
            || ($run->driver_user_id === null && in_array($run->source, self::SELF_STARTED_SOURCES, true));
    }

    /** The step limit of a turn: the configured number plus the steps a person added while it ran. */
    public static function turnLimit(TaskRun $run): int
    {
        return (int) config('yak.max_turns') + (int) $run->getAttribute('extra_turns');
    }

    public function message(string $reason, int $assistantTurns): string
    {
        $limit = $reason === self::ASSISTANT_TURNS
            ? "{$assistantTurns} steps"
            : (int) config('yak.threads.turn_wall_clock_minutes') . ' minutes';

        return "Yak paused this turn after {$limit}. Yak keeps everything it has done so far. Reply or press Keep going to pick up where it stopped.";
    }
}
