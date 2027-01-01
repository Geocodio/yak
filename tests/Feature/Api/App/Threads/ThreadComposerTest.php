<?php

use App\Enums\RunnerState;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ContractFixture;

const APP_COMPOSER_VOLATILE = ['thread.id', 'thread.rootThreadId', 'thread.preview.targets.*.threadId', 'messages.*.id', 'messages.*.uuid', 'question.taskId', 'teleport.command', 'teleport.link'];

/** @return array{0: Thread, 1: User, 2: TaskRun} a private thread with a running turn that has a step limit */
function appComposerThread(): array
{
    config(['yak.max_turns' => 300]);
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($user, ['title' => 'Retry failed uploads', 'name' => 'retry-failed-uploads', 'repo' => 'example/api', 'runner_state' => RunnerState::Idle, 'sandbox_state' => ThreadSandboxState::None]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'sentry', 'started_by_user_id' => $user->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'driver_user_id' => null, 'source' => 'sentry', 'assistant_turns' => 262, 'cost_usd' => 1.25, 'num_turns' => 10, 'total_ms' => 60_000]);

    return [$thread, $user, $run];
}

function appStoppedAgentIds(Thread $thread): array
{
    return array_values(array_map(fn (array $command): string => $command['taskId'], array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'stop_agent')));
}

it('serves the slash commands of the web composer, the built-in ones alone before a session listed any', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appComposerThread();
    $headers = phoneHeadersFor($user);

    $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonPath('slashCommands.capturedAt', null)
        ->assertJsonCount(1, 'slashCommands.commands');

    $thread->forceFill([
        'slash_commands' => [
            ['name' => 'review', 'description' => 'Review the diff', 'argumentHint' => '[focus]', 'kind' => 'skill'],
            ['name' => 'clear', 'description' => 'Claude clear', 'argumentHint' => null, 'kind' => 'command'],
        ],
        'slash_commands_captured_at' => now(),
    ])->save();

    $response = $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonPath('slashCommands.capturedAt', '2026-11-15T12:00:00+00:00')
        ->assertJsonPath('slashCommands.commands.0.name', 'clear')
        ->assertJsonPath('slashCommands.commands.0.kind', 'yak')
        ->assertJsonPath('slashCommands.commands.1', ['name' => 'review', 'description' => 'Review the diff', 'argumentHint' => '[focus]', 'kind' => 'skill'])
        ->assertJsonCount(2, 'slashCommands.commands');

    expect($response->json('slashCommands'))->toBe(app(SlashCommands::class)->forThread($thread->fresh()));
});

it('shows the turn and the running agents on thread show, also to a share recipient', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appComposerThread();
    $thread->forceFill(['event_sequence' => 40, 'slash_commands' => [['name' => 'review', 'description' => 'Review the diff', 'argumentHint' => '[focus]', 'kind' => 'skill']], 'slash_commands_captured_at' => now()])->save();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone', 'description' => 'Read the spec', 'started_at' => now()->subMinutes(5)]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'atwo', 'description' => 'Build mockups', 'started_at' => now()->subMinutes(2), 'stop_requested_at' => now()]);
    ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id, 'task_id' => 'adone']);

    $response = $this->getJson(appThreadPath($thread), phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('composer.turn', ['steps' => 262, 'limit' => 300, 'canAddSteps' => true, 'stepsToAdd' => 300, 'startedAt' => '2026-11-15T11:41:00+00:00', 'isRunning' => true])
        ->assertJsonPath('agents.runningCount', 2)
        ->assertJsonPath('agents.running.0', ['id' => 'aone', 'name' => 'Read the spec', 'state' => 'running', 'startedAt' => '2026-11-15T11:55:00+00:00'])
        ->assertJsonPath('agents.running.1.state', 'stopping')
        ->assertJsonCount(2, 'agents.running');
    ContractFixture::assertMatches('app', 'thread-composer', $response->json(), APP_COMPOSER_VOLATILE);

    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $user, ThreadShareMode::People, [$recipient->id]);
    $this->getJson(appThreadPath($thread), phoneHeadersFor($recipient))->assertOk()
        ->assertJsonCount(2, 'slashCommands.commands')
        ->assertJsonPath('agents.runningCount', 2);
});

it('caps the short agent list and counts them all', function () {
    [$thread, $user] = appComposerThread();
    ThreadAgent::factory()->count(23)->create(['thread_id' => $thread->id]);

    $this->getJson(appThreadPath($thread), phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('agents.runningCount', 23)
        ->assertJsonCount(20, 'agents.running');
});

it('raises the step limit of the running turn by the same steps on every call', function () {
    [$thread, $user, $run] = appComposerThread();
    $headers = phoneHeadersFor($user);

    $response = $this->postJson(appThreadPath($thread, '/step-limit'), [], $headers)->assertOk()
        ->assertExactJson(['status' => 'raised', 'added' => 300, 'turn' => ['steps' => 262, 'limit' => 600, 'canAddSteps' => true, 'stepsToAdd' => 300, 'startedAt' => $run->agent_started_at->toIso8601String(), 'isRunning' => true]]);
    expect($run->refresh()->extra_turns)->toBe(300);
    ContractFixture::assertMatches('app', 'thread-step-limit', $response->json(), ['turn.startedAt']);

    $this->postJson(appThreadPath($thread, '/step-limit'), [], $headers)->assertOk()->assertJsonPath('turn.limit', 900);

    expect($run->refresh()->extra_turns)->toBe(600);
});

it('refuses a step limit raise with no limited turn', function (string $case) {
    [$thread, $user, $run] = appComposerThread();
    $case === 'started by a person' ? $run->update(['driver_user_id' => $user->id]) : $run->update(['turn_state' => TurnState::Completed]);

    $response = $this->postJson(appThreadPath($thread, '/step-limit'), [], phoneHeadersFor($user))->assertStatus(409)
        ->assertExactJson(['error' => 'no_step_limit', 'message' => 'This thread has no step limit to raise right now.']);

    expect($run->refresh()->extra_turns)->toBe(0);
    ContractFixture::assertMatches('app', 'error-no-step-limit', $response->json());
})->with(['started by a person', 'no turn running']);

it('stops every running agent and answers the agents that remain', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appComposerThread();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone', 'description' => 'Read the spec']);
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'atwo', 'description' => 'Build mockups']);
    ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id, 'task_id' => 'adone']);

    $response = $this->postJson(appThreadPath($thread, '/agents/stop'), [], phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('status', 'stopping')
        ->assertJsonPath('stopped', 2)
        ->assertJsonPath('agents.runningCount', 2)
        ->assertJsonPath('agents.running.0.state', 'stopping');

    expect(appStoppedAgentIds($thread))->toBe(['aone', 'atwo'])
        ->and(ThreadAgent::query()->where('task_id', 'adone')->value('stop_requested_at'))->toBeNull();
    ContractFixture::assertMatches('app', 'thread-agents-stop', $response->json());
});

it('answers idle when no agent runs, and a repeat asks the runner again for the ones still running', function () {
    [$thread, $user] = appComposerThread();
    $headers = phoneHeadersFor($user);

    $idle = $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertOk()
        ->assertExactJson(['status' => 'idle', 'stopped' => 0, 'agents' => ['runningCount' => 0, 'running' => []]]);
    ContractFixture::assertMatches('app', 'thread-agents-stop-idle', $idle->json());

    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertOk()->assertJsonPath('stopped', 1);
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertOk()->assertJsonPath('stopped', 1)->assertJsonPath('agents.running.0.state', 'stopping');
    expect(appStoppedAgentIds($thread))->toBe(['aone', 'aone']);

    ThreadAgent::query()->update(['status' => ThreadAgentStatus::Stopped, 'finished_at' => now()]);
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertOk()->assertJsonPath('status', 'idle');
});

it('fails the agents when the runner is gone', function () {
    [$thread, $user] = appComposerThread();
    $thread->forceFill(['runner_state' => RunnerState::None])->save();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);

    $this->postJson(appThreadPath($thread, '/agents/stop'), [], phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('stopped', 1)
        ->assertJsonPath('agents.runningCount', 0);

    expect(appStoppedAgentIds($thread))->toBe([]);
});

it('has no agents on thread show and no stop route when subagents are off', function () {
    [$thread, $user] = appComposerThread();
    ThreadAgent::factory()->create(['thread_id' => $thread->id]);
    config(['yak.threads.subagents' => false]);
    $headers = phoneHeadersFor($user);

    $this->getJson(appThreadPath($thread), $headers)->assertOk()->assertJsonPath('agents', ['runningCount' => 0, 'running' => []]);
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertNotFound();
});

it('changes nothing for a person the thread is not shared with', function () {
    [$thread, , $run] = appComposerThread();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);
    $headers = phoneHeadersFor(User::factory()->create());

    $this->postJson(appThreadPath($thread, '/step-limit'), [], $headers)->assertNotFound();
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertNotFound();

    expect($run->refresh()->extra_turns)->toBe(0)
        ->and(appStoppedAgentIds($thread))->toBe([])
        ->and(ThreadAgent::query()->whereNotNull('stop_requested_at')->count())->toBe(0);
});

it('limits each composer route to 30 a minute', function (string $suffix) {
    [$thread, $user] = appComposerThread();
    [$device, $headers] = phoneWithHeaders(['user_id' => $user->id]);

    foreach (range(1, 29) as $ignored) {
        RateLimiter::hit(md5('app-composer' . 'composer:' . $device->id));
    }

    expect($this->postJson(appThreadPath($thread, $suffix), [], $headers)->status())->not->toBe(429);
    $this->postJson(appThreadPath($thread, $suffix), [], $headers)->assertStatus(429);
})->with(['/step-limit', '/agents/stop']);

it('keeps the composer routes out of the throttle bucket other routes share', function () {
    [$thread, $user] = appComposerThread();
    $headers = phoneHeadersFor($user);

    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit(sha1((string) $user->id));
    }

    $this->getJson('/api/app/v1/threads/new/repository-access?repo=example/web', $headers)->assertStatus(429);
    $this->postJson(appThreadPath($thread, '/agents/stop'), [], $headers)->assertOk();
    $this->postJson(appThreadPath($thread, '/step-limit'), [], $headers)->assertOk();
});
