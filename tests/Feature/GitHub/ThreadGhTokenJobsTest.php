<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\InstallThreadGhTokenJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** A thread with a running sandbox whose running turn was asked for by the given person, or by the system. */
function runningThreadOf(?User $person): Thread
{
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create([
        'task_run_id' => $run->id,
        'kind' => TurnMessageKind::Prompt,
        'text' => 'Do it',
        'source' => $person === null ? 'system' : 'thread',
        'author_user_id' => $person?->id,
        'author_name' => $person?->name,
    ]);

    return $thread;
}

it('installs a refreshed token in the running sandboxes of that person only', function () {
    [$person, $other] = [1111, 2222];
    $person = User::factory()->withGitHub($person)->create(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token']);
    $other = User::factory()->withGitHub($other)->create(['github_access_token' => 'ghu_other', 'github_refresh_token' => 'ghr_other']);
    $mine = runningThreadOf($person);
    runningThreadOf($other);
    runningThreadOf(null);
    Queue::fake();

    app()->call([new SpreadPersonGhTokenJob($person->id), 'handle']);

    expect(Queue::pushed(InstallThreadGhTokenJob::class)->pluck('threadId')->all())->toBe([$mine->id]);
});

it('installs the token only in an open thread with a running sandbox', function () {
    $threads = [];
    foreach (['running' => [], 'closed' => ['status' => ThreadStatus::Closed], 'paused' => ['sandbox_state' => ThreadSandboxState::Paused]] as $name => $state) {
        [$threads[$name]] = threadWithTask();
        $threads[$name]->forceFill($state + ['sandbox_state' => ThreadSandboxState::Running])->save();
    }
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('install')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->id === $threads['running']->id));

    foreach ([...array_column($threads, 'id'), 0] as $threadId) {
        app()->call([new InstallThreadGhTokenJob($threadId), 'handle'], ['credentials' => $credentials]);
    }
});
