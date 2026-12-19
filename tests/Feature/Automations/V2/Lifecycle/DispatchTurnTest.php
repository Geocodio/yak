<?php

use App\Enums\RunnerState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Services\Automations\AutomationMemory;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;
use Tests\Support\FilesystemSandboxManager;

require_once __DIR__ . '/../../../../Support/ThreadTurnsHelpers.php';

it('seeds the memory, counts the turn for the run and ends the wait before every turn of a run thread', function () {
    $sandbox = new FilesystemSandboxManager;
    $this->app->instance(SandboxManager::class, $sandbox);
    [$thread, $task] = threadWithTask();
    $automation = Automation::factory()->active()->create(['repository' => $thread->repo]);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'thread_id' => $thread->id, 'repository' => $thread->repo, 'state' => 'running', 'asked_at' => now()]);
    $thread->forceFill(['automation_run_id' => $run->id, 'runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();
    $version = app(AutomationMemory::class)->save($automation, $thread->repo, '- remembered');
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('turn')->once();
    $turn = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => 'pending', 'prompt_uuid' => (string) Str::uuid(), 'prompt' => 'go']);

    app(ThreadTurns::class)->dispatchTurn($thread, $turn);

    expect(array_values($sandbox->disks[$thread->id]))->toBe(['- remembered'])
        ->and($turn->refresh()->automation_run_id)->toBe($run->id)
        ->and($run->refresh()->asked_at)->toBeNull()->and($run->memory_version_seen_id)->toBe($version->id);
});
