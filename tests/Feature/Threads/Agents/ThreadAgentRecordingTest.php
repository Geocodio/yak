<?php

use App\Enums\ThreadAgentKind;
use App\Enums\ThreadAgentStatus;
use App\Http\Resources\ThreadAgentsData;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Services\Threads\ThreadAgents;

require_once __DIR__ . '/../../../Support/AgentFixtureHelpers.php';

/**
 * Hands runner lines straight to the recorder, without the driver around it, and publishes their events.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function recordAgentLines(Thread $thread, array $lines): void
{
    $events = [];

    foreach ($lines as $line) {
        app(ThreadAgents::class)->apply($thread, null, $line, $events);
    }

    array_map(fn (Closure $event) => $event(), $events);
}

it('records a workflow with its phases', function () {
    $thread = Thread::factory()->create();

    recordAgentLines($thread, agentFixtureLines('workflow-background'));

    $workflow = ThreadAgent::query()->sole();
    expect($workflow->kind)->toBe(ThreadAgentKind::Workflow)
        ->and($workflow->workflow_name)->toBe('tiny')
        ->and($workflow->is_background)->toBeTrue()
        ->and($workflow->status)->toBe(ThreadAgentStatus::Completed)
        ->and($workflow->workflow_progress)->toBeArray()->not->toBeEmpty();
});

it('marks a stopped agent stopped and lets its child finish on its own', function () {
    $thread = Thread::factory()->create();

    recordAgentLines($thread, agentFixtureLines('agent-parent-stopped'));

    $parent = ThreadAgent::query()->where('depth', 1)->sole();
    $child = ThreadAgent::query()->where('depth', 2)->sole();
    expect($parent->status)->toBe(ThreadAgentStatus::Stopped)
        ->and($child->status)->toBe(ThreadAgentStatus::Completed)
        ->and($child->finished_at->greaterThanOrEqualTo($parent->finished_at))->toBeTrue();
});

it('records the status of a single stopped agent and the prompt Claude gave it', function () {
    $thread = Thread::factory()->create();

    recordAgentLines($thread, agentFixtureLines('agent-stopped'));

    $first = ThreadAgent::query()->orderBy('id')->first();
    expect(ThreadAgent::query()->where('status', ThreadAgentStatus::Stopped)->count())->toBe(1)
        ->and($first->prompt)->toStartWith('Run `for i in $(seq 20)')
        ->and(ThreadAgentsData::row($first)['prompt'])->toStartWith('Run `for i');
});

it('keeps the summary, counts and current work of an agent from its own lines', function () {
    $thread = Thread::factory()->create();
    $lines = agentFixtureLines('agent-progress-summaries');
    // Up to the last progress line, so the final notification does not overwrite what progress recorded.
    $lastProgress = max(array_keys(array_filter($lines, fn (array $line): bool => ($line['subtype'] ?? null) === 'task_progress')));

    recordAgentLines($thread, array_slice($lines, 0, $lastProgress + 1));

    $agent = ThreadAgent::query()->sole();
    expect($agent->summary)->toBe('Running step-7 sleep command')
        ->and($agent->tool_uses)->toBe(8)
        ->and($agent->total_tokens)->toBe(12848)
        ->and($agent->last_tool)->toBe('Bash')
        ->and($agent->last_tool_target)->toStartWith('for i in $(seq 7)')
        ->and(mb_strlen($agent->last_tool_target))->toBeLessThanOrEqual(80)
        // Progress is shown live and not stored.
        ->and(ThreadEvent::query()->pluck('type')->all())->toBe(['agent.started']);
});

it('starts a resumed agent clean, keeps its first task and stores the follow-up where it went on', function () {
    $agent = ThreadAgent::factory()->finished()->create(['prompt' => 'Review the import.', 'summary' => 'The import is safe.', 'last_tool' => 'Bash', 'last_tool_target' => 'npm test', 'total_tokens' => 38200, 'tool_uses' => 12, 'duration_ms' => 180_000]);

    recordAgentLines($agent->thread, [['type' => 'system', 'subtype' => 'task_started', 'task_id' => $agent->task_id, 'task_type' => 'local_agent', 'prompt' => 'Also check empty owners.']]);

    $stored = ThreadEvent::query()->where('thread_id', $agent->thread_id)->orderBy('sequence')->get();
    expect($agent->refresh()->status)->toBe(ThreadAgentStatus::Running)
        ->and($agent->prompt)->toBe('Review the import.')
        ->and([$agent->summary, $agent->last_tool, $agent->last_tool_target])->toBe([null, null, null])
        ->and([$agent->total_tokens, $agent->tool_uses, $agent->duration_ms])->toBe([0, 0, 0])
        ->and($stored->pluck('type')->all())->toBe(['entry', 'agent.started'])
        ->and($stored[0]->payload)->toEqual(['role' => 'user', 'agentId' => $agent->task_id, 'kind' => 'steer', 'text' => 'Also check empty owners.']);
});

it('marks a message forwarded when Claude sends it to the agent, not when an agent does', function () {
    $agent = ThreadAgent::factory()->create(['task_id' => 'aparent']);
    $agent->messages()->create(['text' => 'Also check the config.']);
    $line = ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'SendMessage', 'input' => ['to' => 'aparent', 'message' => 'x']]]]];

    recordAgentLines($agent->thread, [[...$line, 'agent_id' => 'achild'], [...$line, 'parent_tool_use_id' => 'toolu_x']]);
    expect($agent->messages()->sole()->forwarded_at)->toBeNull();

    recordAgentLines($agent->thread, [$line]);
    expect($agent->messages()->sole()->forwarded_at)->not->toBeNull();
});

it('records a stop that the runner could not carry out', function () {
    $thread = Thread::factory()->create();
    [$failed, $other] = ThreadAgent::factory()->count(2)->create(['thread_id' => $thread->id]);

    recordAgentLines($thread, [
        ['type' => 'runner', 'event' => 'agent_stop_failed', 'taskId' => $failed->task_id, 'error' => 'No such task'],
        ['type' => 'runner', 'event' => 'agent_stop_failed', 'taskId' => 'unknown', 'error' => 'x'],
    ]);

    expect($failed->refresh()->stop_error)->toBe('No such task')->and($other->refresh()->stop_error)->toBeNull();
});

it('fails a running agent that the session no longer reports', function () {
    $thread = Thread::factory()->create();
    $background = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'summary' => 'Checking the dark version']);
    $listed = ThreadAgent::factory()->create(['thread_id' => $thread->id]);
    $foreground = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'is_background' => false]);

    recordAgentLines($thread, [['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => [['task_id' => $listed->task_id]]]]);

    expect($background->refresh()->status)->toBe(ThreadAgentStatus::Failed)
        ->and($background->summary)->toBe(ThreadAgents::LEFT_TASK_LIST)
        ->and($listed->refresh()->status)->toBe(ThreadAgentStatus::Running)
        ->and($foreground->refresh()->status)->toBe(ThreadAgentStatus::Running);

    recordAgentLines($thread, [['type' => 'system', 'subtype' => 'session_state_changed', 'state' => 'running']]);
    expect($listed->refresh()->status)->toBe(ThreadAgentStatus::Running);

    recordAgentLines($thread, [['type' => 'system', 'subtype' => 'session_state_changed', 'state' => 'idle']]);
    expect($listed->refresh()->status)->toBe(ThreadAgentStatus::Failed)
        ->and($foreground->refresh()->summary)->toBe(ThreadAgents::SESSION_IDLE)
        ->and(ThreadAgent::hasRunning($thread->id))->toBeFalse();
});

it('derives a short target from a tool input', function () {
    expect(ThreadAgents::targetOf(['file_path' => '/w/sales.html', 'content' => 'x']))->toBe('/w/sales.html')
        ->and(ThreadAgents::targetOf(['command' => str_repeat('a', 100)]))->toBe(str_repeat('a', 80))
        ->and(ThreadAgents::targetOf(['pattern' => '*.php']))->toBe('*.php')
        ->and(ThreadAgents::targetOf(['url' => 'https://x.test']))->toBe('https://x.test')
        ->and(ThreadAgents::targetOf(['description' => 'Explore', 'prompt' => 'p']))->toBe('Explore')
        ->and(ThreadAgents::targetOf(['foo' => 'bar']))->toBeNull();
});
