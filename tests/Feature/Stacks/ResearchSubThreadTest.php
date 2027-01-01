<?php

use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\TurnStuck;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\RetryThreadRestoreJob;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

beforeEach(function () {
    $this->sandbox = app(SandboxManager::class);
    $this->account = ClaudeAccount::factory()->create();
    $this->parent = stackLifeParent(['claude_account_id' => $this->account->id, 'sandbox_host' => 'local']);
    $this->child = stackLifeScout($this->parent);
    $this->runner = app(ResearchChildRunner::class);
});

function stackLifeScout(Thread $parent, string $name = 'scout', string $repo = 'acme/widgets'): Thread
{
    return Thread::factory()->child($parent)->create(['name' => $name, 'kind' => ThreadKind::Research, 'repo' => $repo, 'claude_account_id' => $parent->claude_account_id]);
}

/** Prepares and starts the runner; the sandbox of the parent answers that its address is 10.0.0.7. */
function stackLifeStartScout($test, Thread $child): array
{
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result("2: eth0    inet 10.0.0.7/24 scope global eth0\n"));
    $test->runner->prepare($child);
    $test->runner->start($child->fresh(), $test->account, 'research prompt');

    return collect(app(BrokerStreams::class)->commands("threads:{$child->id}"))->firstWhere('type', 'start_runner');
}

/** @return list<string> every command run in a sandbox, as one line each */
function stackLifeCommandLines($sandbox): array
{
    return collect($sandbox->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']))->values()->all();
}

/** A turn of the research sub-thread after its first one. */
function stackLifeLaterTurn($test): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $test->child->id, 'source' => YakTask::SOURCE_STACK, 'mode' => TaskMode::Research]);
    TaskRun::factory()->create(['thread_id' => $test->child->id, 'yak_task_id' => $task->id, 'claude_account_id' => $test->account->id, 'turn_state' => TurnState::Completed]);

    return app(ThreadTurns::class)->start($task, 'Look at the export again.', null, null);
}

/** A later turn, started while the setup script of the sandbox of the parent fails. */
function stackLifeTurnBehindFailedRestore($test): TaskRun
{
    $test->runner->prepare($test->child);
    $test->parent->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $test->sandbox->destroy($test->parent);
    foreach ([Process::result(), Process::result(), Process::result(), Process::result('', 'boom', 2)] as $result) {
        $test->sandbox->queueExecResult($result);
    }

    return stackLifeLaterTurn($test);
}

it('works in a read-only worktree of its own inside the sandbox of its parent', function () {
    $start = stackLifeStartScout($this, $this->child);
    $child = $this->child->fresh();
    $commands = array_column(array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $this->parent->id), 'arguments'), 'command');

    expect($child->sandbox_container)->toBe('yak-thread-parent')
        ->and($child->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($child->claude_config_dir)->toBe("/home/yak/.claude-{$child->id}")
        ->and($commands[0])->toBe(['mkdir', '-p', "/home/yak/.claude-{$child->id}"])
        ->and($commands[1][2])->toContain('git worktree add --detach')->toContain('chmod -R a-w')
        ->and($commands[1][4])->toBe('/home/yak/research/scout')
        ->and($start['cwd'])->toBe('/home/yak/research/scout')
        ->and($start['start']['cwd'])->toBe('/home/yak/research/scout')
        ->and($start['container'])->toBe('yak-thread-parent')
        ->and($start['start']['claudeConfigDir'])->toBe("/home/yak/.claude-{$child->id}")
        ->and($start['start']['settingSources'])->toBe(['user', 'project', 'local'])
        ->and(app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.0.0.7')?->id)->toBe($this->account->id)
        ->and(app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.0.0.8'))->toBeNull();
});

it('judges its settings by the baseline and the flag of the parent, never by its own', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => str_repeat('b', 64)], 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_changed_at' => null])->save();

    $start = stackLifeStartScout($this, $this->child);

    expect(array_values((array) $start['start']['settingsBaseline']))->toContain(str_repeat('b', 64))
        ->and($start['start']['settingsChanged'])->toBeTrue()
        ->and(implode("\n", stackLifeCommandLines($this->sandbox)))->not->toContain('settings');
});

it('loses its own and the parent credentials when the sandbox of the parent is destroyed', function () {
    $child = stackLifeStartScout($this, $this->child)['start']['placeholder'];
    $this->sandbox->queueExecResult(Process::result("2: eth0    inet 10.0.0.7/24 scope global eth0\n"));
    app(ThreadCommands::class)->startRunner($this->parent, $this->account, null, 'parent prompt');
    $parent = collect(app(BrokerStreams::class)->commands("threads:{$this->parent->id}"))->firstWhere('type', 'start_runner')['start']['placeholder'];
    $resolver = app(AuthProxyPlaceholders::class);
    expect($resolver->resolve($child, '10.0.0.7'))->not->toBeNull()
        ->and($resolver->resolve($parent, '10.0.0.7'))->not->toBeNull();

    app(ThreadSandbox::class)->destroy($this->parent);

    expect($resolver->resolve($child, '10.0.0.7'))->toBeNull()
        ->and($resolver->resolve($parent, '10.0.0.7'))->toBeNull()
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);

    // A sandbox that is built again has the same name; what was handed out before stays refused.
    Thread::query()->whereKey([$this->parent->id, $this->child->id])->update(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-parent']);

    expect($resolver->resolve($child, '10.0.0.7'))->toBeNull()
        ->and($resolver->resolve($parent, '10.0.0.7'))->toBeNull();
});

it('removes only its own worktree and runner when it is closed or released', function (string $how) {
    stackLifeStartScout($this, $this->child);

    $how === 'closed'
        ? app(ThreadCloser::class)->close($this->child->fresh(), 'finished')
        : app(ThreadSandbox::class)->destroy($this->child->fresh());

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['operation'] !== 'exec'), 'operation');
    $cleanup = collect($this->sandbox->calls)->last(fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $this->parent->id)['arguments']['command'];

    expect($operations)->toBe([])
        ->and($cleanup[2])->toContain('git worktree remove')
        ->and($cleanup[4])->toBe('/home/yak/research/scout')
        ->and($cleanup[5])->toBe("/home/yak/.claude-{$this->child->id}")
        ->and($how === 'closed' || in_array('kill', array_column(app(BrokerStreams::class)->commands("threads:{$this->child->id}"), 'type'), true))->toBeTrue()
        ->and($how === 'closed' || $this->child->fresh()->sandbox_container === null)->toBeTrue()
        ->and($this->child->fresh()->status)->toBe($how === 'closed' ? ThreadStatus::Closed : ThreadStatus::Open)
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($this->parent->fresh()->status)->toBe(ThreadStatus::Open);
})->with(['closed', 'released']);

it('keeps the sandbox of the parent busy while only the sub-thread has a turn', function () {
    $this->runner->prepare($this->child);
    expect($this->parent->isSandboxBusy())->toBeFalse();
    TaskRun::factory()->create(['thread_id' => $this->child->id, 'turn_state' => TurnState::Running]);

    app(ThreadSandbox::class)->pauseIfIdle($this->parent);

    expect($this->parent->fresh()->isSandboxBusy())->toBeTrue()
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('builds the worktree again at the head of the parent, wherever the parent is now', function () {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Paused, 'sandbox_host' => 'runner-1']);
    reachableServer('runner-1');
    $this->sandbox->pause($this->parent);

    $this->runner->refreshWorktree($this->child->fresh());

    $commands = collect(stackLifeCommandLines($this->sandbox));
    expect($commands->filter(fn (string $command): bool => str_contains($command, 'git worktree remove')))->toHaveCount(1)
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'git worktree add')))->toHaveCount(2)
        ->and($commands->filter(fn (string $command): bool => $command === "mkdir -p /home/yak/.claude-{$this->child->id}"))->toHaveCount(2)
        ->and(app(SessionFileSync::class)->restored)->toBe([$this->child->id])
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($this->child->fresh()->sandbox_host)->toBe('runner-1');
});

it('reads the parent anew for every later turn, and waits for a place while the parent cannot wake', function (int $places, TurnState $state) {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    $this->child->fresh()->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    $this->sandbox->stop($this->parent, 10);
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-other', 'lock_holder' => ThreadLockHolder::Sandbox]);
    config(['yak.threads.awake_cap' => $places]);

    $run = stackLifeLaterTurn($this);

    expect($run->turn_state)->toBe($state)
        ->and($this->child->fresh()->queued_for_slot_at)->toBeNull()
        ->and(collect(stackLifeCommandLines($this->sandbox))->filter(fn (string $command): bool => str_contains($command, 'git worktree add')))->toHaveCount($state === TurnState::Running ? 2 : 1);
})->with(['every place taken' => [1, TurnState::WaitingForSandbox], 'a free place' => [2, TurnState::Running]]);

it('holds a turn back while the restore of the parent failed, and starts it once that was retried', function () {
    Exceptions::fake();
    $revision = $this->child->fresh()->page_revision;
    $run = stackLifeTurnBehindFailedRestore($this);
    $execCount = count($this->sandbox->calls);

    $this->travel(5)->minutes();
    app(ThreadTurns::class)->resumeWaiting();
    $this->artisan('yak:report-stuck-turns');
    $notice = ThreadNoticeData::for($this->child->fresh());

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending)
        ->and($run->account_slot_held_at)->toBeNull()
        ->and($this->child->fresh()->blocked_reason)->toBeNull()
        ->and($this->parent->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and($this->sandbox->calls)->toHaveCount($execCount)
        ->and($notice)->toMatchArray(['kind' => 'restore_failed', 'title' => 'Rebuilding the sandbox stopped at step 3', 'repo' => 'acme/widgets', 'branch' => 'yak/parent'])
        ->and($notice['body'])->toContain('main thread')
        ->and($notice['restoreSteps'][2]['status'])->toBe('failed')
        ->and($this->child->fresh()->page_revision)->toBeGreaterThan($revision);
    Exceptions::assertNotReported(TurnStuck::class);

    app(ThreadSandbox::class)->restore($this->parent->fresh());
    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('retries the restore of the parent from the research sub-thread, but not while its turn runs', function () {
    Queue::fake();
    $run = stackLifeTurnBehindFailedRestore($this);

    $this->actingAs(User::factory()->create())->post(route('threads.restore.retry', $this->child))->assertSessionHas('success');
    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    Queue::assertPushed(RetryThreadRestoreJob::class, fn (RetryThreadRestoreJob $job): bool => $job->thread->id === $this->parent->id);

    $this->parent->fresh()->update(['restore_requested_at' => null]);
    $run->update(['turn_state' => TurnState::Running]);
    expect(app(ThreadRecovery::class)->retryRestore($this->parent->fresh()))->toBeFalse();

    $run->update(['turn_state' => TurnState::Interrupted]);
    expect(ThreadNoticeData::for($this->child->fresh()))->toBeNull();
});

it('reports what the sandbox said when the worktree cannot be built', function () {
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result(errorOutput: 'mkdir: cannot create directory: Permission denied', exitCode: 1));

    expect(fn () => $this->runner->prepare($this->child))->toThrow(RuntimeException::class, 'Permission denied');
});

it('looks at another repository through a read-only checkout with user settings only', function () {
    $other = stackLifeScout($this->parent, 'elsewhere', 'acme/website');
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('install')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->id === $this->parent->id));
    $credentials->shouldReceive('ensureFresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    $this->runner = app(ResearchChildRunner::class);

    $start = stackLifeStartScout($this, $other);

    $clone = collect($this->sandbox->calls)->where('operation', 'exec')->pluck('arguments.command')->first(fn (array $command): bool => str_contains($command[2] ?? '', 'gh repo clone'));
    expect($clone[2])->toContain('chmod -R a-w')->not->toContain('worktree add')->not->toContain('git clone')
        ->and($clone[4])->toBe('/home/yak/research/elsewhere')
        ->and($clone[5])->toBe('acme/website')
        ->and($start['start']['settingSources'])->toBe(['user']);
});

it('says in words the parent can act on that another repository cannot be checked out', function () {
    $other = stackLifeScout($this->parent, 'elsewhere', 'acme/website');
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result('', 'HTTP 404: Not Found', 1));
    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('install', 'ensureFresh');

    expect(fn () => app(ResearchChildRunner::class)->prepare($other))->toThrow(RuntimeException::class, 'Yak could not check out acme/website read-only');
});
