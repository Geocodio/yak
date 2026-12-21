<?php

use App\Enums\RunnerState;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\ThreadAllowance;
use App\Models\ThreadEvent;
use App\Models\ThreadSession;
use App\Services\Threads\Holds\EndedAllowances;
use App\Services\Threads\ThreadRetryReset;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

function pendingRunFor($thread, $task): TaskRun
{
    return TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'claude_account_id' => $thread->claude_account_id,
        'turn_state' => 'pending',
        'prompt_uuid' => (string) Str::uuid(),
        'prompt' => 'go',
    ]);
}

it('starts the runner without a resume session when fresh_session_pending is set, then clears the flag', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    $thread->forceFill(['fresh_session_pending' => true])->save();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->once()->withArgs(fn ($t, $a, $resume) => $resume === null);
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));

    expect($thread->refresh()->fresh_session_pending)->toBeFalse();
});

it('resumes the active session without the flag', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->once()->withArgs(fn ($t, $a, $resume) => $resume === 'old-session');
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));
});

it('replaces a live idle runner, which holds the old session, when a fresh session is pending', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    $thread->forceFill(['fresh_session_pending' => true, 'runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('kill')->once()->ordered();
    $fakes['commands']->shouldReceive('startRunner')->once()->ordered()->withArgs(fn ($t, $a, $resume) => $resume === null);
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));
});

it('ends the active allowances when a runner starts without a resume id and appends the event', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    $thread->forceFill(['fresh_session_pending' => true])->save();
    $active = ThreadAllowance::factory()->count(2)->create(['thread_id' => $thread->id]);
    ThreadAllowance::factory()->create(['thread_id' => $thread->id, 'removed_at' => now()]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->once();
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));

    expect(ThreadAllowance::query()->where('thread_id', $thread->id)->active()->count())->toBe(0)
        ->and(ThreadAllowance::query()->where('thread_id', $thread->id)->whereNotNull('ended_at')->count())->toBe(2)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'allowances.ended')->get()->map->payload->all())->toBe([['count' => 2, 'ids' => $active->pluck('public_id')->all()]]);
});

it('keeps the allowances when the session resumes', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    ThreadAllowance::factory()->create(['thread_id' => $thread->id]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->once();
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));

    expect(ThreadAllowance::query()->active()->count())->toBe(1)
        ->and(ThreadEvent::query()->where('type', 'allowances.ended')->exists())->toBeFalse();
});

it('ends the open held steps with the allowances, and when a retry starts over', function () {
    [$thread, $task] = threadWithTask();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    app(EndedAllowances::class)->endFor($thread);
    expect($hold->refresh()->answer?->value)->toBe('ended');

    $second = StepHold::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    app(ThreadRetryReset::class)->prepare($task);

    expect($second->refresh()->answer?->value)->toBe('ended')->and($thread->refresh()->fresh_session_pending)->toBeTrue();
});

it('replaces a live runner that started without a settings baseline, resuming its session', function () {
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    Repository::factory()->create(['slug' => $thread->repo]);
    fakeSettingsBaselineGitHub();
    $thread->forceFill(['settings_baseline' => null, 'runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('kill')->once()->ordered();
    $fakes['commands']->shouldReceive('startRunner')->once()->ordered()->withArgs(fn ($t, $a, $resume) => $resume === 'old-session');
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->dispatchTurn($thread, pendingRunFor($thread, $task));
});
