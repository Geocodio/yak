<?php

namespace App\Services\Threads;

use App\Agents\ClaudeCodeOutputParser;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Models\TaskRun;

/**
 * Rebuilds the result the CLI path used to return from the turn's recorded
 * result event, so the after-turn code reads one shape.
 */
final class TurnResult
{
    public static function toAgentRunResult(TaskRun $run): AgentRunResult
    {
        $durationMs = $run->agent_started_at !== null && $run->finished_at !== null
            ? (int) $run->agent_started_at->diffInMilliseconds($run->finished_at, true)
            : 0;

        $event = $run->last_result_event;
        $result = self::fromEvent($event, (int) $run->assistant_turns, $durationMs, (float) $run->recorded_cost_usd);

        // A session that never started has a result line without text, and any other error line holds the raw words of the
        // API: what Yak recorded about its runner says why in plain words.
        if ($run->runner_failure !== null && (! is_array($event) || isset($event['startup_failure_reason']) || ($event['is_error'] ?? false) === true)) {
            return $result->stoppedBy(
                new TaskStop(StopKind::YakStopped, $run->runner_failure['summary'], $run->runner_failure['detail']),
                $run->runner_failure['category'],
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|mixed  $event  the last `result` line of the turn
     */
    public static function fromEvent(mixed $event, int $assistantMessages, int $durationMs, float $costUsd): AgentRunResult
    {
        if (! is_array($event)) {
            return AgentRunResult::failure('Claude Code stopped without sending a result, and the runner reported no error.', '{}');
        }

        $event['num_turns'] = $assistantMessages;
        $event['duration_ms'] = $durationMs;
        $event['total_cost_usd'] = $costUsd;

        return ClaudeCodeOutputParser::parse(json_encode($event, JSON_THROW_ON_ERROR));
    }
}
