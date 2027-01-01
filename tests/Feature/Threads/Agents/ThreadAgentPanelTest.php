<?php

use App\Enums\TurnState;
use App\Http\Resources\ThreadAgentsData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function agentLogEntry(Thread $thread, int $sequence, array $payload): ThreadEvent
{
    return ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => $payload]);
}

function agentText(Thread $thread, int $sequence, string $text, ?string $agentId = null): ThreadEvent
{
    return agentLogEntry($thread, $sequence, ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $text]], ...array_filter(['agentId' => $agentId])]);
}

it('reads one agent log with its own steps and tool output, and leaves them out of the log of Claude', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone', 'tool_use_id' => 'toolu_agent']);

    agentLogEntry($thread, 2, ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_main', 'name' => 'Agent', 'input' => ['prompt' => 'go']]]]);
    agentLogEntry($thread, 3, ['role' => 'assistant', 'agentId' => 'aone', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_a1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]);
    agentLogEntry($thread, 4, ['role' => 'tool_result', 'agentId' => 'aone', 'toolUseId' => 'toolu_a1', 'isError' => false, 'text' => 'file.txt']);
    agentText($thread, 5, 'Other agent', 'atwo');
    agentText($thread, 6, 'Found by tool use id', 'toolu_agent');
    agentText($thread, 7, 'Back in Claude');
    agentLogEntry($thread, 8, ['role' => 'assistant', 'agentId' => 'aone', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_child', 'name' => 'Agent', 'input' => ['description' => 'Same', 'prompt' => 'p']]]]);
    $this->actingAs(User::factory()->create());

    $response = $this->getJson(route('threads.agents.log', [$thread, 'aone']))->assertOk();

    expect($response->json('nextCursor'))->toBeNull()
        ->and(array_column($response->json('entries'), 'id'))->toBe([3, 6, 8])
        ->and(array_column($response->json('entries'), 'number'))->toBe([1, 2, 3])
        ->and($response->json('entries.0.kind'))->toBe('tool')
        ->and($response->json('entries.0.input'))->toBe('ls')
        ->and($response->json('entries.0.output'))->toBe('file.txt')
        ->and($response->json('entries.0.agentToolUseIds'))->toBe([])
        ->and($response->json('entries.2.agentToolUseIds'))->toBe(['toolu_child']);

    $claude = $this->getJson("/threads/{$thread->public_id}/runs/{$run->id}/log")->assertOk();

    expect(array_column($claude->json('entries'), 'id'))->toBe([2, 7]);
});

it('pages an agent log 50 steps at a time by cursor', function () {
    $thread = Thread::factory()->create();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);

    foreach (range(2, 52) as $sequence) {
        agentText($thread, $sequence, "Step {$sequence}", 'aone');
    }

    $this->actingAs(User::factory()->create());
    $first = $this->getJson(route('threads.agents.log', [$thread, 'aone']))->assertOk();
    $second = $this->getJson(route('threads.agents.log', [$thread, 'aone']) . '?cursor=' . $first->json('nextCursor'))->assertOk();

    expect($first->json('entries'))->toHaveCount(50)
        ->and($first->json('nextCursor'))->toBe(51)
        ->and($second->json('entries'))->toHaveCount(1)
        ->and($second->json('entries.0.number'))->toBe(51)
        ->and($second->json('nextCursor'))->toBeNull();
});

it('sends the agents of a thread with their messages to the page', function () {
    $this->withoutVite();
    $thread = Thread::factory()->create();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);
    ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id, 'task_id' => 'atwo']);
    $user = User::factory()->create();
    $agent->messages()->create(['text' => 'Check the config', 'user_id' => $user->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);

    $this->actingAs($user)->get(route('threads.show', $thread))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('agents.runningCount', 1)
            ->where('agents.main.state', 'waiting')
            ->where('agents.main.runningAgents', 1)
            ->has('agents.agents', 2)
            ->where('agents.agents.0.id', 'aone')
            ->where('agents.agents.0.messages.0.text', 'Check the config')
            ->where('agents.agents.0.messages.0.forwardedAt', null)
            ->where('agents.agents.1.status', 'completed'));
});

it('shapes an agent row, with a connection tool named in words, and the main agent state', function () {
    $thread = Thread::factory()->create();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'total_tokens' => 1234, 'tool_uses' => 3, 'last_tool' => 'mcp__linear__save_comment']);

    $data = ThreadAgentsData::for($thread);

    expect($data['main'])->toBe(['state' => 'waiting', 'stepsThisTurn' => null, 'runningAgents' => 1])
        ->and($data['agents'][0])->toMatchArray(['id' => $agent->task_id, 'kind' => 'agent', 'status' => 'running', 'totalTokens' => 1234, 'toolUses' => 3, 'lastTool' => 'Linear: save comment', 'depth' => 1, 'messages' => []])
        ->and(ThreadAgentsData::for(Thread::factory()->create())['main']['state'])->toBe('idle');
});

it('lists the sub-threads of the thread beside its agents without a query per child', function () {
    $thread = Thread::factory()->create();
    $addChild = fn () => Thread::factory()->create(['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id]);
    $countQueries = function () use ($thread): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = ThreadAgentsData::for($thread);
        DB::disableQueryLog();

        return [$data, count(DB::getQueryLog())];
    };
    $children = [$addChild()];
    [, $oneChild] = $countQueries();
    array_push($children, $addChild(), $addChild());

    [$data, $threeChildren] = $countQueries();

    expect(array_column($data['subThreads'], 'id'))->toBe(array_column($children, 'public_id'))
        ->and($data['subThreads'][0])->toHaveKeys(['id', 'name', 'title', 'kind', 'state', 'step', 'branch', 'pullRequestUrl'])
        ->and($threeChildren)->toBe($oneChild);
});
