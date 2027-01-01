<?php

use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\RunStats;
use App\DataTransferObjects\RunUsage;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\Telemetry\Contracts\TelemetrySink;
use App\Services\Telemetry\RunContext;
use App\Services\Telemetry\RunRecorder;
use App\Services\Telemetry\Telemetry;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/** @return array{0: YakTask, 1: TaskRun, 2: mixed} */
function recordedTurn(array|false $event = [], ?FakeSandboxManager $shell = null): array
{
    Queue::fake();
    fakeAfterTurnCollaborators(shell: $shell);
    [$task, $run] = endedTurn($event, [], ['slug' => 'acme/widgets']);
    $finishedAt = $run->fresh()->finished_at;

    runFinisher($run);

    return [$task->refresh(), $run->refresh(), $finishedAt];
}

function recordedAgentResult(bool $isError = false, ?RunStats $stats = null, ?RunUsage $usage = null): AgentRunResult
{
    return new AgentRunResult(sessionId: 'sess_run', resultSummary: $isError ? 'it broke' : 'Done', costUsd: 1.25, numTurns: 7, durationMs: 90_000, isError: $isError, rawOutput: '{}', usage: $usage, stats: $stats, permissionDenials: 2);
}

it('writes one row for a run with what the agent reported', function () {
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'source' => 'slack', 'attempts' => 2]);
    $stats = new RunStats;
    $stats->cliVersion = '2.1.300';
    $stats->toolStarted('mcp__linear__get_issue');
    $stats->toolFinished('mcp__linear__get_issue', true, 400);
    $stats->apiRetry('rate_limit');
    $stats->assistantMessage('msg_1', 'opus', ['input_tokens' => 10]);

    $recorder = RunRecorder::start($task, TaskRunKind::Retry, 'App\Jobs\Example', now()->subSeconds(5));
    expect(RunContext::currentRunId())->toBe($recorder->id());
    $recorder->mark('sandbox_create');
    $recorder->agentStarted(new AgentRunRequest(prompt: 'abc', systemPrompt: 'de', containerName: 'c', timeoutSeconds: 1, maxBudgetUsd: 1.0, maxTurns: 1, model: 'claude-opus-4-6', resumeSessionId: 'old', effort: 'high'));
    $recorder->agentFinished(recordedAgentResult(stats: $stats, usage: new RunUsage(inputTokens: 1000, outputTokens: 500, cacheReadTokens: 20_000, cacheCreationTokens: 300, apiDurationMs: 60_000)));
    $recorder->partUsage([]);
    $recorder->gitStats(['commits' => 2, 'files' => 3, 'insertions' => 40, 'deletions' => 5]);
    $recorder->closePostAgent();
    $recorder->mark('push');
    $recorder->finish();
    $recorder->finish();

    $run = TaskRun::sole();
    expect($run->only(['yak_task_id', 'attempt_number', 'job_class', 'queue', 'repo', 'source', 'queue_wait_ms', 'model', 'effort', 'resumed', 'prompt_chars', 'session_id', 'num_turns', 'permission_denials', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_creation_tokens', 'agent_api_ms', 'tool_calls', 'tool_errors', 'tool_ms', 'mcp_calls', 'api_retries', 'assistant_messages', 'cli_version', 'commits', 'files_changed', 'lines_added', 'lines_removed', 'error_message']))
        ->toEqual(['yak_task_id' => $task->id, 'attempt_number' => 2, 'job_class' => 'App\Jobs\Example', 'queue' => 'yak-claude', 'repo' => 'acme/widgets', 'source' => 'slack', 'queue_wait_ms' => 5000, 'model' => 'claude-opus-4-6', 'effort' => 'high', 'resumed' => true, 'prompt_chars' => 5, 'session_id' => 'sess_run', 'num_turns' => 7, 'permission_denials' => 2, 'input_tokens' => 1000, 'output_tokens' => 500, 'cache_read_tokens' => 20_000, 'cache_creation_tokens' => 300, 'agent_api_ms' => 60_000, 'tool_calls' => 1, 'tool_errors' => 1, 'tool_ms' => 400, 'mcp_calls' => 1, 'api_retries' => 1, 'assistant_messages' => 1, 'cli_version' => '2.1.300', 'commits' => 2, 'files_changed' => 3, 'lines_added' => 40, 'lines_removed' => 5, 'error_message' => null])
        ->and((float) $run->cost_usd)->toBe(1.25)
        ->and($run->outcome)->toBe(TaskRunOutcome::Success)
        ->and($run->model_usage)->toBe(['opus' => ['input' => 10, 'output' => 0, 'cache_read' => 0, 'cache_creation' => 0]])
        ->and($run->api_retry_breakdown)->toBe(['rate_limit' => 1])
        ->and($run->tool_breakdown)->toBe(['mcp__linear__get_issue' => ['calls' => 1, 'errors' => 1, 'ms' => 400]])
        ->and($run->finished_at->equalTo(now()))->toBeTrue()
        ->and($run->only(['sandbox_create_ms', 'git_prepare_ms', 'agent_ms', 'post_agent_ms']))->each->toBeInt()
        ->and(array_keys($run->stages))->toBe(['push'])
        ->and(RunContext::currentRunId())->toBeNull();
});

it('ends a run with the error of the agent even when something else fails later', function () {
    $recorder = RunRecorder::start(YakTask::factory()->create(), TaskRunKind::Initial, 'Job');
    $recorder->recordOutcome(recordedAgentResult(isError: true));
    $recorder->failed(new LogicException('push failed'));
    $recorder->finish();

    $run = TaskRun::sole();
    expect($run->outcome)->toBe(TaskRunOutcome::Error)
        ->and($run->error_message)->toContain('it broke')
        ->and($run->queue_wait_ms)->toBeNull();
});

it('says why a run failed outside the agent, or that it ended without an outcome', function (Closure $given, string $subtype, string $message) {
    $recorder = RunRecorder::start(YakTask::factory()->create(), TaskRunKind::Initial, 'Job');
    $given($recorder);
    $recorder->finish();

    $run = TaskRun::sole();
    expect($run->outcome)->toBe(TaskRunOutcome::Exception)->and($run->error_subtype)->toBe($subtype)->and($run->error_message)->toBe($message);
})->with([
    'an exception' => [fn (RunRecorder $recorder) => $recorder->failed(new LogicException(str_repeat('a', 2001))), 'LogicException', str_repeat('a', 2000)],
    'a message' => [fn (RunRecorder $recorder) => $recorder->failed('no sandbox', 'sandbox'), 'sandbox', 'no sandbox'],
    'nothing' => [fn (RunRecorder $recorder) => null, 'unknown', 'Run ended without a recorded outcome'],
]);

it('adds the outcome and git numbers to the row of a turn and keeps its timing', function () {
    [$task, $run, $finishedAt] = recordedTurn(resultEvent('Done'));

    expect(TaskRun::count())->toBe(1)
        ->and([$run->yak_task_id, $run->kind, $run->outcome, $run->commits])->toBe([$task->id, TaskRunKind::Initial, TaskRunOutcome::Success, 1])
        ->and($run->finished_at->equalTo($finishedAt))->toBeTrue()
        ->and($run->worker_peak_mb)->toBeGreaterThan(0);
});

it('records how a turn ended', function (array|false $event, Closure $shell, TaskRunOutcome $outcome, ?string $subtype, ?string $message) {
    [, $run] = recordedTurn($event, $shell());

    expect($run->outcome)->toBe($outcome)->and($run->error_subtype)->toBe($subtype);
    $message === null ? expect($run->error_message)->toBeNull() : expect($run->error_message)->toContain($message);
})->with([
    'the agent hit its limit' => [fn () => resultEvent('', ['is_error' => true, 'subtype' => 'error_max_turns']), fn () => null, TaskRunOutcome::Error, 'error_max_turns', 'max turns'],
    'no result at all' => [false, fn () => null, TaskRunOutcome::Error, 'agent_error', 'without sending a result'],
    'the push failed' => [[], fn () => (new FakeSandboxManager)->failCommand('git push', 'remote rejected'), TaskRunOutcome::Exception, 'RuntimeException', 'remote rejected'],
    'no commits' => [[], fn () => (new FakeSandboxManager)->setCommitCount(0), TaskRunOutcome::NoChanges, null, null],
]);

it('records a retry as its own run and adds it to the totals of the task', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets', 'path' => '/home/yak/repos/widgets']);
    $task = YakTask::factory()->retrying()->create(['repo' => 'acme/widgets', 'cost_usd' => 2.0, 'num_turns' => 10, 'duration_ms' => 50_000]);

    $run = finishTaskTurn(FinishRetryTurnJob::class, $task, new FakeSandboxManager, resultEvent('Done', ['total_cost_usd' => 1.25, 'num_turns' => 7, 'duration_ms' => 90_000]), TaskRunKind::Retry);

    expect(TaskRun::sole()->is($run))->toBeTrue()
        ->and([$run->refresh()->kind, $run->outcome])->toBe([TaskRunKind::Retry, TaskRunOutcome::Success])
        ->and((float) $task->refresh()->cost_usd)->toBeGreaterThan(2.0);
});

it('records nothing about a run while telemetry is off, and the turn still finishes', function () {
    config(['yak.telemetry.enabled' => false]);
    app()->forgetInstance(Telemetry::class);
    app()->forgetInstance(TelemetrySink::class);

    $recorder = RunRecorder::start(YakTask::factory()->create(), TaskRunKind::Initial, 'Job');
    $recorder->finish();
    expect($recorder->id())->toBeNull()->and(TaskRun::count())->toBe(0);

    [$task, $run] = recordedTurn();

    expect($run->outcome)->toBe(TaskRunOutcome::Success)
        ->and($run->worker_peak_mb)->toBeNull()->and($task->status->value)->toBe('awaiting_ci');
});
