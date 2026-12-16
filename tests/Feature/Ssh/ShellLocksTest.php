<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\SyncSandboxKeysJob;
use App\Jobs\Threads\EngageShellLocksJob;
use App\Jobs\Threads\ReleaseShellLocksJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Ssh\ShellLocks;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Cache::flush();
    Queue::fake();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->dana = User::factory()->withGitHub(random_int(1000, 999999))->create(['name' => 'Dana', 'github_access_token' => 'ghu_a', 'github_refresh_token' => 'ghr_a']);
    $this->sam = User::factory()->create(['name' => 'Sam']);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $this->run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => $this->dana->id, 'author_name' => 'Dana']);
});

/** Queues the answer of one engage: the shell list. */
function queueShells(object $test, string $list): void
{
    $test->sandboxes->queueExecResult(Process::result($list));
}

function helperCalls(object $test, string $command): array
{
    return collect($test->sandboxes->calls)
        ->map(fn (array $call): array => $call['arguments']['command'])
        ->filter(fn (array $command_) => ($command_[0] ?? '') === 'sudo' && ($command_[3] ?? '') === $command)
        ->values()
        ->all();
}

it('lets the turn start at once when nobody else has a shell', function () {
    queueShells($this, "{$this->dana->id}-web-10 0 /dev/pts/1\n");

    expect(app(ShellLocks::class)->engage($this->thread))->toBeTrue()
        ->and(app(ShellLocks::class)->statusFor($this->thread, $this->sam))->toBeNull();
    Queue::assertNotPushed(EngageShellLocksJob::class);
});

it('warns a teammate first, then pauses the web terminal and ends the SSH session after ten seconds', function () {
    $list = "{$this->sam->id}-web-11 0 /dev/pts/2\n{$this->sam->id}-cli-12 0 /dev/pts/3\n{$this->dana->id}-web-13 0 /dev/pts/4\n";
    queueShells($this, $list);

    expect(app(ShellLocks::class)->engage($this->thread))->toBeFalse();

    $warned = helperCalls($this, 'warn');
    expect($warned)->toHaveCount(1)
        ->and($warned[0][4])->toBe("{$this->sam->id}-cli-12")
        ->and(collect($this->sandboxes->calls)->pluck('arguments.stdin')->implode(''))->toContain("Dana sent a message, and Yak will use Dana's GitHub account\r\nfor that turn. This SSH session closes in 10 seconds.")
        ->and(helperCalls($this, 'freeze'))->toBe([])
        ->and(helperCalls($this, 'kill'))->toBe([])
        ->and(app(ShellLocks::class)->statusFor($this->thread, $this->sam))->toMatchArray(['person' => 'Dana', 'state' => 'warning'])
        ->and(app(ShellLocks::class)->statusFor($this->thread, $this->dana))->toBeNull();
    Queue::assertPushed(EngageShellLocksJob::class);

    queueShells($this, $list);
    expect(app(ShellLocks::class)->engage($this->thread))->toBeFalse();

    $this->travel(11)->seconds();
    queueShells($this, $list);

    expect(app(ShellLocks::class)->engage($this->thread))->toBeTrue()
        ->and(array_column(helperCalls($this, 'freeze'), 4))->toBe(["{$this->sam->id}-web-11"])
        ->and(array_column(helperCalls($this, 'kill'), 4))->toBe(["{$this->sam->id}-cli-12"])
        ->and(app(ShellLocks::class)->statusFor($this->thread, $this->sam)['state'])->toBe('paused');
});

it('lets the terminal check keep only a shell that a lock warned or froze', function () {
    $this->withToken('secret-token');
    config(['yak.ssh.internal_token' => 'secret-token']);

    $this->postJson('/internal/ssh/terminal/check', ['thread_id' => $this->thread->id, 'user_id' => $this->sam->id])->assertForbidden();

    queueShells($this, "{$this->sam->id}-web-11 0 /dev/pts/2\n");
    app(ShellLocks::class)->engage($this->thread);

    $this->postJson('/internal/ssh/terminal/check', ['thread_id' => $this->thread->id, 'user_id' => $this->sam->id])->assertOk();
});

it('opens the frozen shells after the turn once no person token is left, and writes the keys back', function () {
    queueShells($this, "{$this->sam->id}-web-11 0 /dev/pts/2\n");
    app(ShellLocks::class)->engage($this->thread);
    $this->travel(11)->seconds();
    queueShells($this, "{$this->sam->id}-web-11 0 /dev/pts/2\n");
    app(ShellLocks::class)->engage($this->thread);

    // The turn is still running for Dana: nothing opens.
    app(ShellLocks::class)->release($this->thread);
    expect(helperCalls($this, 'thaw-all'))->toBe([]);

    $this->run->update(['turn_state' => TurnState::Completed]);
    (new ReleaseShellLocksJob($this->thread->id))->handle(app(ShellLocks::class));

    expect(helperCalls($this, 'thaw-all'))->toHaveCount(1)
        ->and(app(ShellLocks::class)->statusFor($this->thread, $this->sam))->toBeNull()
        ->and(ShellLocks::lockedThreadIds())->toBe([]);
    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->id === $this->thread->id);
});

it('keeps the shells frozen while a person token of the sandbox is still live', function () {
    queueShells($this, "{$this->sam->id}-web-11 0 /dev/pts/2\n");
    app(ShellLocks::class)->engage($this->thread);
    $this->travel(11)->seconds();
    queueShells($this, "{$this->sam->id}-web-11 0 /dev/pts/2\n");
    app(ShellLocks::class)->engage($this->thread);
    $this->run->update(['turn_state' => TurnState::Completed]);

    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('holdsPersonTokens')->andReturn(true);

    expect(fn () => app(ShellLocks::class)->release($this->thread))->toThrow(RuntimeException::class)
        ->and(helperCalls($this, 'thaw-all'))->toBe([])
        ->and(ShellLocks::lockedThreadIds())->toBe([$this->thread->id]);
});

it('writes the keys back after a turn that locked nothing', function () {
    $this->run->update(['turn_state' => TurnState::Completed]);

    (new ReleaseShellLocksJob($this->thread->id))->handle(app(ShellLocks::class));

    Queue::assertPushed(SyncSandboxKeysJob::class);
});
