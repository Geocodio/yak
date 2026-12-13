<?php

use App\Enums\RunnerState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';

afterEach(fn () => stopThrowawayRedis());

it('opens a running agent, shows its steps and stops it', function () {
    useThrowawayRedis();
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $thread = Thread::factory()->private($owner)->create(['runner_state' => RunnerState::Idle]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'pr_url' => null]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone', 'tool_use_id' => 'toolu_agent', 'description' => 'Build company mockups', 'started_at' => now()->subMinutes(6), 'total_tokens' => 41210, 'tool_uses' => 23, 'summary' => 'Company pages are done.', 'prompt' => 'Build the company list page.']);
    $events = [
        ['turn', ['turnId' => $run->id, 'state' => 'running']],
        ['entry', ['role' => 'assistant', 'messageId' => 'm2', 'blocks' => [['type' => 'tool_use', 'id' => $agent->tool_use_id, 'name' => 'Agent', 'input' => ['description' => 'Build company mockups']]]]],
        ['entry', ['role' => 'user', 'agentId' => 'aone', 'kind' => 'prompt', 'text' => 'Build the company list page.']],
        ['entry', ['role' => 'assistant', 'messageId' => 'a1', 'agentId' => 'aone', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_step1', 'name' => 'Bash', 'input' => ['command' => 'echo agent-step-one']]]]],
        ['entry', ['role' => 'tool_result', 'agentId' => 'aone', 'toolUseId' => 'toolu_step1', 'isError' => false, 'text' => 'agent-step-one']],
        ['turn', ['turnId' => $run->id, 'state' => 'completed']],
    ];

    foreach ($events as $sequence => [$type, $payload]) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence + 1, 'type' => $type, 'payload' => $payload]);
    }

    $thread->forceFill(['event_sequence' => count($events)])->save();

    $page = visit(route('threads.show', $thread));
    waitUntilPresent($page, '[data-testid="thread-dock-toggle-agents"]');
    $page->click('[data-testid="thread-dock-toggle-agents"]')
        ->click('[data-testid="agent-row"][data-agent-id="aone"]')
        ->assertSeeIn('[data-testid="agent-detail-title"]', 'Build company mockups')
        ->assertSeeIn('[data-testid="agent-detail"]', 'echo agent-step-one')
        ->click('[data-testid="agent-detail"] [data-testid="agent-stop"]');
    waitUntilSeen($page, 'Stopping');
    waitUntilQuiet($page);

    $page->assertNoJavaScriptErrors();
    expect($agent->refresh()->stop_requested_at)->not->toBeNull();
});
