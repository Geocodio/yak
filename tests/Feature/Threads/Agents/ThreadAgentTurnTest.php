<?php

use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadAgentKind;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Events\TurnStarted;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadRequestStatus;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/AgentFixtureHelpers.php';

/** Lets the given seconds pass and ticks the driver once. */
function tickAfterSeconds(int $seconds): void
{
    test()->travel($seconds)->seconds();
    app(ThreadDriver::class)->tick();
}

function agentReplyOf(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->where('kind', TaskRunKind::AgentFollowUp)->sole();
}

it('keeps the thread working after the reply and turns the agents answer into one follow-up run', function () {
    Event::fake([TurnStarted::class, TurnCompleted::class, TurnFailed::class]);
    [$thread, $run] = agentFixtureTurn();
    $fixture = 'background-agents-session-state';
    $replyOver = agentFixtureIndexAfter($fixture, fn (array $line): bool => ($line['type'] ?? null) === 'command_lifecycle' && ($line['state'] ?? null) === 'completed');

    playAgentFixture($thread, $fixture, 0, $replyOver);

    $agent = ThreadAgent::query()->where('thread_id', $thread->id)->orderBy('id')->first();
    expect(ThreadAgent::query()->count())->toBe(2)
        ->and($agent->task_id)->toBe('a657fe1a0f4bd68b8')
        ->and($agent->kind)->toBe(ThreadAgentKind::Agent)
        ->and($agent->agent_type)->toBe('general-purpose')
        ->and($agent->description)->toBe('Background sleep A')
        ->and($agent->is_background)->toBeTrue()
        ->and($agent->depth)->toBe(1)
        ->and($agent->parent_task_id)->toBeNull()
        ->and($agent->task_run_id)->toBe($run->id)
        ->and($agent->status)->toBe(ThreadAgentStatus::Running)
        ->and($agent->tool_use_id)->toStartWith('toolu_');

    tickAfterSeconds(60);

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('working')
        ->and($thread->refresh()->isSandboxBusy())->toBeTrue();
    Event::assertDispatchedTimes(TurnCompleted::class, 1);

    playAgentFixture($thread, $fixture, $replyOver);

    $followUp = agentReplyOf($thread);
    $agents = ThreadAgent::query()->get();
    expect($followUp->turn_state)->toBe(TurnState::Running)
        ->and($followUp->prompt_uuid)->toBeNull()
        ->and($followUp->yak_task_id)->toBe($run->yak_task_id)
        ->and($followUp->claude_account_id)->toBe($run->claude_account_id)
        ->and($followUp->agent_started_at)->not->toBeNull()
        ->and($followUp->assistant_turns)->toBe(3)
        ->and($followUp->last_result_event['origin']['kind'])->toBe('task-notification')
        ->and($agents->pluck('task_id')->all())->toBe(['a657fe1a0f4bd68b8', 'a8561f7f6c67ff93f'])
        ->and($agents->pluck('status')->unique()->all())->toBe([ThreadAgentStatus::Completed])
        ->and($agents->pluck('follow_up_run_id')->unique()->all())->toBe([$followUp->id])
        ->and($agents->first()->total_tokens)->toBeGreaterThan(0)
        ->and($thread->refresh()->lock_turn_id)->toBe((string) $followUp->id);
    Event::assertDispatched(TurnStarted::class, fn (TurnStarted $event): bool => $event->run->is($followUp));

    $stored = ThreadEvent::query()->where('thread_id', $thread->id)->whereIn('type', ['agent.started', 'agent.progress', 'agent.finished'])->orderBy('sequence')->get();
    expect($stored->pluck('type')->unique()->values()->all())->toBe(['agent.started', 'agent.finished'])
        ->and($stored->where('type', 'agent.started')->first()->payload)->toMatchArray(['id' => 'a657fe1a0f4bd68b8', 'kind' => 'agent', 'status' => 'running', 'depth' => 1, 'description' => 'Background sleep A'])
        ->and($stored->where('type', 'agent.finished')->first()->payload)->toMatchArray(['id' => 'a657fe1a0f4bd68b8', 'status' => 'completed']);

    tickAfterSeconds(60);

    expect($followUp->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(ThreadAgents::isQuietTurn($followUp))->toBeFalse()
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('done');
    Event::assertDispatchedTimes(TurnCompleted::class, 2);
});

it('counts a reply to an agent to the account of the runner that writes it, after the thread switched to another', function () {
    [$thread, $run] = agentFixtureTurn();
    $fixture = 'background-agents-session-state';
    $replyOver = agentFixtureIndexAfter($fixture, fn (array $line): bool => ($line['type'] ?? null) === 'result') + 1;
    playAgentFixture($thread, $fixture, 0, $replyOver);
    tickAfterSeconds(60);
    $thread->refresh()->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'runner_claude_account_id' => $run->claude_account_id])->save();

    playAgentFixture($thread, $fixture, $replyOver);

    expect(agentReplyOf($thread)->claude_account_id)->toBe($run->claude_account_id);
});

it('adds no agent row or event when the same lines arrive again', function () {
    [$thread] = agentFixtureTurn();

    playAgentFixture($thread, 'background-agents-session-state');
    $events = ThreadEvent::query()->count();
    playAgentFixture($thread, 'background-agents-session-state');

    expect(ThreadAgent::query()->count())->toBe(2)->and(ThreadEvent::query()->count())->toBe($events);
});

it('counts the replies of agents inside the grace window as part of the turn of the person', function () {
    [$thread, $run] = agentFixtureTurn();
    $replyOver = agentFixtureIndexAfter('background-agents-session-state', fn (array $line): bool => ($line['type'] ?? null) === 'result');

    playAgentFixture($thread, 'background-agents-session-state', 0, $replyOver);
    tickAfterSeconds(22);
    playAgentFixture($thread, 'background-agents-session-state', $replyOver);
    tickAfterSeconds(31);

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->where('kind', TaskRunKind::AgentFollowUp)->count())->toBe(0)
        ->and(ThreadAgent::query()->pluck('follow_up_run_id')->unique()->all())->toBe([$run->id]);
});

it('ends the turn and opens a follow-up when agents work long after the reply', function () {
    [$thread, $run] = agentFixtureTurn();
    // The agents' tool calls are open here: their results come five minutes later.
    $callsOpen = agentFixtureIndexAfter('background-agents-session-state', fn (array $line): bool => ($line['subtype'] ?? null) === 'task_progress', skip: 1);

    playAgentFixture($thread, 'background-agents-session-state', 0, $callsOpen);
    tickAfterSeconds(31);
    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);

    tickAfterSeconds(300);
    playAgentFixture($thread, 'background-agents-session-state', $callsOpen);
    tickAfterSeconds(31);

    $followUp = agentReplyOf($thread);
    expect($followUp->turn_state)->toBe(TurnState::Completed)
        ->and(TaskRun::query()->where('turn_state', TurnState::StoppedByGuard)->exists())->toBeFalse()
        ->and(ThreadAgent::query()->pluck('follow_up_run_id')->unique()->all())->toBe([$followUp->id]);
});

it('opens a follow-up for a nested agent that finishes after its parent was stopped', function () {
    [$thread] = agentFixtureTurn();
    $parentAnswered = agentFixtureIndexAfter('agent-parent-stopped', fn (array $line): bool => ($line['type'] ?? null) === 'result', skip: 1);

    playAgentFixture($thread, 'agent-parent-stopped', 0, $parentAnswered);
    tickAfterSeconds(120);
    playAgentFixture($thread, 'agent-parent-stopped', $parentAnswered);

    $reply = TaskRun::query()->where('thread_id', $thread->id)->where('kind', TaskRunKind::AgentFollowUp)->latest('id')->first();
    expect(ThreadAgent::query()->where('depth', 2)->sole()->follow_up_run_id)->toBe($reply->id);
});

it('nests an agent under the one that started it, tags their steps and does not count them as steps of the turn', function () {
    [$thread, $run] = agentFixtureTurn();

    playAgentFixture($thread, 'nested-agents-forwarded');

    $parent = ThreadAgent::query()->where('depth', 1)->sole();
    $child = ThreadAgent::query()->where('depth', 2)->sole();
    $entries = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->get();
    $tags = $entries->pluck('payload.agentId')->filter()->unique()->sort()->values()->all();
    $mainSteps = collect(agentFixtureLines('nested-agents-forwarded'))
        ->filter(fn (array $line): bool => ($line['type'] ?? null) === 'assistant' && ! isset($line['parent_tool_use_id']) && ! isset($line['agent_id']))->count();

    expect($child->parent_task_id)->toBe($parent->task_id)
        ->and($child->is_background)->toBeFalse()
        ->and($tags)->toBe(collect([$parent->task_id, $child->task_id])->sort()->values()->all())
        ->and($entries->reject(fn (ThreadEvent $event): bool => isset($event->payload['agentId']))->pluck('payload.role')->contains('result'))->toBeTrue()
        ->and($run->refresh()->assistant_turns)->toBe($mainSteps);
});

it('opens no follow-up for agents it failed itself', function () {
    Event::fake([TurnStarted::class]);
    [$thread, $run] = agentFixtureTurn();
    $run->update(['turn_state' => TurnState::Completed]);
    ThreadAgent::factory()->count(2)->create(['thread_id' => $thread->id]);
    app(ThreadAgents::class)->failAll($thread);

    playAgentFixture($thread, 'natural-turn-end', 0, 4);

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('kind', TaskRunKind::AgentFollowUp)->count())->toBe(0)
        ->and(ThreadAgent::query()->where('needs_follow_up', false)->count())->toBe(2);
    Event::assertNotDispatched(TurnStarted::class);
});

it('lets a reply to an agent run on while the server of the sandbox is unreachable', function () {
    Event::fake([TurnStarted::class]);
    [$thread, $run] = agentFixtureTurn();
    $run->update(['turn_state' => TurnState::Completed]);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::ServerUnreachable])->save();
    ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id]);

    playAgentFixture($thread, 'natural-turn-end', 0, 4);

    $reply = agentReplyOf($thread);
    expect($reply->turn_state)->toBe(TurnState::Running)
        ->and($reply->completion_event_emitted_at)->toBeNull()
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Busy);
});

it('records a reply to an agent as failed and silent when the thread is blocked or not Yak\'s', function (Closure $block) {
    Event::fake([TurnStarted::class, TurnFailed::class]);
    [$thread, $run] = agentFixtureTurn();
    $run->update(['turn_state' => TurnState::Completed]);
    $block($thread);
    $agents = ThreadAgent::factory()->finished()->count(2)->create(['thread_id' => $thread->id, 'task_run_id' => $run->id]);

    playAgentFixture($thread, 'natural-turn-end', 0, 4);

    $reply = agentReplyOf($thread);
    expect($reply->turn_state)->toBe(TurnState::Failed)
        ->and($reply->completion_event_emitted_at)->not->toBeNull()
        ->and($agents->map->refresh()->pluck('follow_up_run_id')->unique()->all())->toBe([$reply->id])
        ->and($thread->refresh()->lock_turn_id)->not->toBe((string) $reply->id);
    Event::assertNotDispatched(TurnStarted::class);
    Event::assertNotDispatched(TurnFailed::class);
})->with([
    'usage limit' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save()],
    'on a computer' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save()],
]);

it('takes the account slot for a reply to an agent even when the account is full', function () {
    Event::fake([TurnStarted::class]);
    [$thread, $run] = agentFixtureTurn();
    $run->update(['turn_state' => TurnState::Completed]);
    $account = $thread->claudeAccount;
    $account->update(['max_concurrent_turns' => 1]);
    TaskRun::factory()->create(['claude_account_id' => $account->id, 'account_slot_held_at' => now(), 'turn_state' => TurnState::Running]);
    ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id]);

    playAgentFixture($thread, 'natural-turn-end', 0, 4);

    $reply = agentReplyOf($thread);
    expect($reply->turn_state)->toBe(TurnState::Running)->and($reply->account_slot_held_at)->not->toBeNull();
});

it('records nothing about agents with the subagents flag off', function () {
    [$thread, $run] = agentFixtureTurn();
    config(['yak.threads.subagents' => false]);
    $owner = User::factory()->create();
    $thread->forceFill(['owner_user_id' => $owner->id])->save();
    $stale = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    playAgentFixture($thread, 'nested-agents-forwarded');

    expect(ThreadAgent::query()->count())->toBe(1)
        ->and(ThreadEvent::query()->where('type', 'like', 'agent.%')->count())->toBe(0)
        ->and(ThreadEvent::query()->where('type', 'entry')->get()->contains(fn (ThreadEvent $event): bool => isset($event->payload['agentId'])))->toBeFalse()
        ->and(TaskRun::query()->where('kind', TaskRunKind::AgentFollowUp)->count())->toBe(0)
        ->and(ThreadAgent::hasRunning($thread->id))->toBeFalse()
        ->and($thread->refresh()->isSandboxBusy())->toBeTrue();

    $run->update(['turn_state' => TurnState::Completed]);
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None])->save();

    expect($thread->refresh()->isSandboxBusy())->toBeFalse()
        ->and(ThreadRequestStatus::for($thread)['key'])->not->toBe('working');

    $this->actingAs($owner);
    $this->post(route('threads.agents.stop-all', $thread))->assertNotFound();
    $this->post(route('threads.agents.stop', [$thread, $stale->task_id]))->assertNotFound();
    $this->post(route('threads.agents.messages.store', [$thread, $stale->task_id]), ['message' => 'hi'])->assertNotFound();
    $this->getJson(route('threads.agents.log', [$thread, $stale->task_id]))->assertNotFound();
});
