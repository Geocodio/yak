<?php

use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

beforeEach(function (): void {
    $uuid = (string) Str::uuid();
    [$this->thread, $this->run] = runningTurnFor(['prompt_uuid' => $uuid, 'prompt' => 'Do the thing', 'agent_started_at' => now()]);
    $this->owner = User::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'started_by_user_id' => $this->owner->id]);
    $this->run->update(['yak_task_id' => $task->id]);
    $this->thread->forceFill(['owner_user_id' => $this->owner->id, 'sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Running, 'settings_baseline' => []])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $this->run->id, 'uuid' => $uuid, 'state' => 'started']);
    $this->commands = Mockery::mock(ThreadCommands::class);
    $this->commands->shouldReceive('kill', 'turn', 'interrupt', 'revokePlaceholder')->byDefault();
    $this->commands->shouldReceive('startRunner')->byDefault()->andReturnUsing(fn (Thread $thread) => $thread->forceFill(['runner_state' => RunnerState::Busy])->save());
    app()->instance(ThreadCommands::class, $this->commands);
});

/** The two lines of a turn that the overloaded API ends. */
function threadDriverOverload(Thread $thread, int $firstSequence): void
{
    pushRunnerLine($thread, $firstSequence, ['type' => 'assistant', 'is_api_error_message' => true, 'api_error_status' => 529, 'error' => 'overloaded', 'message' => ['id' => 'm1', 'model' => '<synthetic>', 'content' => [['type' => 'text', 'text' => 'API Error: 529 Overloaded']]]]);
    pushRunnerLine($thread, $firstSequence + 1, ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 529, 'terminal_reason' => 'api_error', 'result' => 'API Error: 529 Overloaded', 'session_id' => 'session-1']);
}

function threadDriverEventText(Thread $thread): string
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->get()->pluck('payload')->toJson();
}

it('keeps the turn open, says why and when, and goes on once the API answers', function (): void {
    threadDriverOverload($this->thread, 1);

    expect($this->run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($this->run->restart_count)->toBe(0)
        ->and(threadDriverEventText($this->thread))->not->toContain('API Error');
    $this->actingAs($this->owner)->get("/threads/{$this->thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('claudeWait.summary', "Claude's API is overloaded. The problem is at Anthropic, not in your repository.")
        ->where('claudeWait.retryAt', now()->addMinutes(5)->toIso8601String()));

    $this->travel(4)->minutes();
    app(RunnerRecovery::class)->recoverDue();

    expect($this->thread->refresh()->runner_state)->toBe(RunnerState::None);

    $this->commands->shouldReceive('startRunner')->once()->andReturnUsing(fn (Thread $thread) => $thread->forceFill(['runner_state' => RunnerState::Busy])->save());
    $this->travel(1)->minutes();
    app(RunnerRecovery::class)->recoverDue();

    expect($this->thread->refresh()->runner_state)->toBe(RunnerState::Busy)
        ->and($this->run->refresh()->restart_count)->toBe(0);
    $this->get("/threads/{$this->thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('claudeWait', null));

    pushRunnerLine($this->thread, 3, ['type' => 'assistant', 'message' => ['id' => 'm2', 'content' => [['type' => 'text', 'text' => 'I go on.']]]]);

    expect($this->run->refresh()->claude_wait)->toBeNull()
        ->and(ThreadEvent::query()->where('type', 'claude.back')->sole()->payload)->toEqual(['cause' => 'overloaded', 'seconds' => 300]);
});

it('waits three times without using a restart, is no orphan meanwhile, and then fails with the reason', function (): void {
    $this->run->task->update(['status' => TaskStatus::Running]);
    $this->run->update(['restart_count' => (int) config('yak.threads.runner_restart_cap')]);

    foreach ([5, 10, 20] as $index => $minutes) {
        threadDriverOverload($this->thread, 1 + $index * 2);
        expect($this->run->refresh()->claude_wait['waits'])->toBe($index + 1);
        $this->travel($minutes)->minutes();
        app(RunnerRecovery::class)->recoverDue();
        expect($this->thread->refresh()->runner_state)->toBe(RunnerState::Busy, "after the wait of {$minutes} minutes");
    }

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($this->run->task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($this->run->refresh()->turn_state)->toBe(TurnState::Running);

    threadDriverOverload($this->thread, 7);

    expect($this->run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($this->run->runner_failure)->toEqual([
            'category' => 'claude_unavailable',
            'summary' => "Claude's API was overloaded for 35 minutes, and Yak tried again 3 times. The problem is at Anthropic, not in your repository.",
            'detail' => 'API Error: 529 Overloaded',
        ])
        ->and($this->thread->refresh()->runner_state)->toBe(RunnerState::None);
});

it('keeps the end of the wait when the server of the sandbox stops answering', function () {
    threadDriverOverload($this->thread, 1);
    $thread = $this->thread->refresh()->forceFill(['sandbox_host' => 'runner-1']);

    app(RunnerRecovery::class)->recover($thread);

    expect($thread->runner_restart_at->toIso8601String())->toBe(now()->addMinutes(5)->toIso8601String());
});

it('tries again at once when a person asks, only while it waits, and without using an automatic wait', function (): void {
    $this->actingAs($this->owner)->post("/threads/{$this->thread->public_id}/claude/try-now")->assertRedirect();

    expect($this->thread->refresh()->runner_restart_at)->toBeNull();

    threadDriverOverload($this->thread, 1);
    $this->post("/threads/{$this->thread->public_id}/claude/try-now")->assertRedirect();
    app(RunnerRecovery::class)->recoverDue();

    expect($this->thread->refresh()->runner_state)->toBe(RunnerState::Busy);

    // A double click on each of the later waits.
    foreach ([3, 5, 7] as $firstSequence) {
        threadDriverOverload($this->thread, $firstSequence);
        expect($this->run->refresh()->claude_wait['waits'])->toBe(1);

        app(RunnerRecovery::class)->tryClaudeNow($this->thread);
        app(RunnerRecovery::class)->tryClaudeNow($this->thread);
        app(RunnerRecovery::class)->recoverDue();
    }

    expect($this->run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('hides the action of a private thread from other people', function (): void {
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    threadDriverOverload($this->thread, 1);

    $this->actingAs(User::factory()->create())->post("/threads/{$this->thread->public_id}/claude/try-now")->assertNotFound();

    expect($this->run->refresh()->claude_wait['retryAt'])->toBe(now()->addMinutes(5)->toIso8601String());
});

it('leaves no runner behind when a person stops the wait', function (): void {
    threadDriverOverload($this->thread, 1);

    app(ThreadTurns::class)->stop($this->thread, $this->owner);
    $this->commands->shouldNotReceive('startRunner');
    $this->travel(5)->minutes();
    app(RunnerRecovery::class)->recoverDue();

    expect($this->run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->runner_state)->toBe(RunnerState::None);
});

it('plans no restart any more when the runaway guard ends the turn during the wait', function (): void {
    config(['yak.threads.turn_wall_clock_minutes' => 3]);
    threadDriverOverload($this->thread, 1);

    $this->travel(4)->minutes();
    app(ThreadDriver::class)->tick();

    expect($this->run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and($this->thread->refresh()->runner_state)->toBe(RunnerState::None)
        ->and($this->thread->runner_restart_at)->toBeNull();
});

it('says that Yak reconnected once Claude writes after a refused placeholder', function (): void {
    foreach (['assistant', 'result'] as $index => $type) {
        pushRunnerLine($this->thread, $index + 1, ['type' => $type, 'is_error' => true, 'is_api_error_message' => true, 'api_error_status' => 403, 'result' => 'API Error: 403 unknown placeholder', 'session_id' => 's1', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => 'API Error: 403 unknown placeholder']]]]);
    }

    expect(ThreadEvent::query()->where('type', 'claude.back')->exists())->toBeFalse();

    pushRunnerLine($this->thread, 3, ['type' => 'assistant', 'message' => ['id' => 'm2', 'content' => [['type' => 'text', 'text' => 'I go on.']]]]);

    expect(ThreadEvent::query()->where('type', 'claude.back')->sole()->payload['cause'])->toBe('reconnected')
        ->and(threadDriverEventText($this->thread))->not->toContain('API Error');
});

it('shows a try of Claude Code only once the short first ones are over', function (): void {
    foreach ([1, 2, 3] as $attempt) {
        pushRunnerLine($this->thread, $attempt, ['type' => 'system', 'subtype' => 'api_retry', 'attempt' => $attempt, 'max_retries' => 10, 'error_status' => 529, 'error' => 'overloaded']);
    }

    expect(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'entry')->sole()->payload)->toEqual(['role' => 'system', 'subtype' => 'api_retry', 'cause' => 'overloaded', 'attempt' => 3, 'maxRetries' => 10]);
});
