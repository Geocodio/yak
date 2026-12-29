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
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandbox = app(SandboxManager::class);
    $this->account = ClaudeAccount::factory()->create();
    $this->parent = Thread::factory()->create([
        'sandbox_container' => 'yak-thread-parent',
        'sandbox_host' => 'local',
        'sandbox_state' => ThreadSandboxState::Running,
        'claude_account_id' => $this->account->id,
    ]);
    $this->child = Thread::factory()->child($this->parent)->create([
        'name' => 'scout',
        'kind' => ThreadKind::Research,
        'claude_account_id' => $this->account->id,
    ]);
    $this->runner = app(ResearchChildRunner::class);
});

function startedResearchChild($test): void
{
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result("2: eth0    inet 10.0.0.7/24 scope global eth0\n"));
    $test->runner->prepare($test->child);
    $test->runner->start($test->child->fresh(), $test->account, 'research prompt');
}

function worktreesAdded($sandbox): int
{
    return collect($sandbox->calls)->where('operation', 'exec')->filter(fn (array $call): bool => str_contains(implode(' ', $call['arguments']['command']), 'git worktree add'))->count();
}

it('gives the child its own config dir and worktree path', function () {
    $this->runner->prepare($this->child);

    $child = $this->child->fresh();
    $commands = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $this->parent->id), 'arguments');

    expect($child->sandbox_container)->toBe('yak-thread-parent')
        ->and($child->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($child->claude_config_dir)->toBe("/home/yak/.claude-{$child->id}")
        ->and($child->sharesParentSandbox())->toBeTrue()
        ->and(array_column($commands, 'command')[0])->toBe(['mkdir', '-p', "/home/yak/.claude-{$child->id}"])
        ->and(array_column($commands, 'command')[1][2])->toContain('git worktree add --detach')
        ->and(array_column($commands, 'command')[1][4])->toBe('/home/yak/research/scout');
});

it('resolves the research child placeholder against the parent container', function () {
    startedResearchChild($this);

    $start = collect(app(BrokerStreams::class)->commands("threads:{$this->child->id}"))->firstWhere('type', 'start_runner');
    $placeholder = $start['start']['placeholder'];

    expect($start['cwd'])->toBe('/home/yak/research/scout')
        ->and($start['start']['cwd'])->toBe('/home/yak/research/scout')
        ->and($start['container'])->toBe('yak-thread-parent')
        ->and($start['start']['claudeConfigDir'])->toBe("/home/yak/.claude-{$this->child->id}")
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.0.0.7')?->is($this->account))->toBeTrue();
});

it('revokes parent and child placeholders when the parent sandbox is destroyed', function () {
    startedResearchChild($this);
    app(ThreadCommands::class)->startRunner($this->parent, $this->account, null, 'parent prompt');
    $commands = app(BrokerStreams::class);
    $childPlaceholder = collect($commands->commands("threads:{$this->child->id}"))->firstWhere('type', 'start_runner')['start']['placeholder'];
    $parentPlaceholder = collect($commands->commands("threads:{$this->parent->id}"))->firstWhere('type', 'start_runner')['start']['placeholder'];
    $resolver = app(AuthProxyPlaceholders::class);
    $ip = '';

    expect($resolver->resolve($childPlaceholder, '10.0.0.7'))->not->toBeNull();

    app(ThreadSandbox::class)->destroy($this->parent);

    // The parent exec for its container ip returned an empty address in the fake, so check by every ip it could be bound to.
    expect($resolver->resolve($childPlaceholder, '10.0.0.7'))->toBeNull()
        ->and($resolver->resolve($parentPlaceholder, $ip))->toBeNull()
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('closing a research child leaves the parent container running', function () {
    startedResearchChild($this);

    app(ThreadCloser::class)->close($this->child->fresh(), 'finished');

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['operation'] !== 'exec'), 'operation');
    $cleanup = collect($this->sandbox->calls)->last(fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $this->parent->id)['arguments']['command'];

    expect($operations)->not->toContain('destroy', 'stop', 'pause')
        ->and($cleanup[2])->toContain('git worktree remove')
        ->and($cleanup[4])->toBe('/home/yak/research/scout')
        ->and($cleanup[5])->toBe("/home/yak/.claude-{$this->child->id}")
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($this->parent->fresh()->status)->toBe(ThreadStatus::Open)
        ->and($this->child->fresh()->status)->toBe(ThreadStatus::Closed);
});

it('kills the child runner when its sandbox is released', function () {
    startedResearchChild($this);

    app(ThreadSandbox::class)->destroy($this->child->fresh());

    expect(collect(app(BrokerStreams::class)->commands("threads:{$this->child->id}"))->pluck('type')->all())->toContain('kill')
        ->and($this->child->fresh()->sandbox_container)->toBeNull();
});

it('keeps the parent sandbox busy while only the child has a turn', function () {
    $this->runner->prepare($this->child);
    expect($this->parent->isSandboxBusy())->toBeFalse();

    TaskRun::factory()->create(['thread_id' => $this->child->id, 'turn_state' => TurnState::Running]);

    app(ThreadSandbox::class)->pauseIfIdle($this->parent);

    expect($this->parent->fresh()->isSandboxBusy())->toBeTrue()
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('recreates the worktree at the parent head for a later message', function () {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $this->sandbox->pause($this->parent);

    $this->runner->refreshWorktree($this->child->fresh());

    $commands = collect($this->sandbox->calls)->where('operation', 'exec')->pluck('arguments.command')->map(fn (array $command): string => implode(' ', $command));

    expect($commands->filter(fn (string $command): bool => str_contains($command, 'git worktree remove')))->toHaveCount(1)
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'git worktree add')))->toHaveCount(2)
        ->and($this->parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('restores the child session into a recreated config dir on refreshWorktree', function () {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $this->sandbox->pause($this->parent);

    $this->runner->refreshWorktree($this->child->fresh());

    $commands = collect($this->sandbox->calls)->where('operation', 'exec')->pluck('arguments.command')->map(fn (array $command): string => implode(' ', $command));

    expect($commands->contains("mkdir -p /home/yak/.claude-{$this->child->id}"))->toBeTrue()
        ->and(app(SessionFileSync::class)->restored)->toBe([$this->child->id]);
});

it('reads the parent at its current head for every later turn, whoever starts it', function () {
    $this->runner->prepare($this->child);
    $task = YakTask::factory()->create(['thread_id' => $this->child->id, 'source' => YakTask::SOURCE_STACK, 'mode' => TaskMode::Research]);
    TaskRun::factory()->create(['thread_id' => $this->child->id, 'yak_task_id' => $task->id, 'claude_account_id' => $this->account->id, 'turn_state' => TurnState::Completed]);
    $worktreesBefore = worktreesAdded($this->sandbox);

    app(ThreadTurns::class)->start($task, 'Look at the export again.', null, null);

    expect(worktreesAdded($this->sandbox))->toBe($worktreesBefore + 1);
});

it('waits for a place when the parent of a later turn cannot wake', function (int $places, TurnState $state) {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    $this->child->fresh()->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    $this->sandbox->stop($this->parent, 10);
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-other', 'lock_holder' => ThreadLockHolder::Sandbox]);
    config(['yak.threads.awake_cap' => $places]);
    $task = YakTask::factory()->create(['thread_id' => $this->child->id, 'source' => YakTask::SOURCE_STACK, 'mode' => TaskMode::Research]);
    TaskRun::factory()->create(['thread_id' => $this->child->id, 'yak_task_id' => $task->id, 'claude_account_id' => $this->account->id, 'turn_state' => TurnState::Completed]);

    $run = app(ThreadTurns::class)->start($task, 'Look at the export again.', null, null);

    expect($run->turn_state)->toBe($state)
        ->and($this->child->fresh()->queued_for_slot_at)->toBeNull();
})->with(['every place taken' => [1, TurnState::WaitingForSandbox], 'a free place' => [2, TurnState::Running]]);

/** A later turn of the research child, started while the setup script of the parent's sandbox fails. */
function researchTurnBehindFailedRestore($test): TaskRun
{
    $test->runner->prepare($test->child);
    $test->parent->update(['branch' => 'yak/parent', 'sandbox_state' => ThreadSandboxState::Destroyed]);
    $test->sandbox->destroy($test->parent);
    foreach ([Process::result(), Process::result(), Process::result(), Process::result('', 'boom', 2)] as $result) {
        $test->sandbox->queueExecResult($result);
    }
    $task = YakTask::factory()->create(['thread_id' => $test->child->id, 'source' => YakTask::SOURCE_STACK, 'mode' => TaskMode::Research]);
    TaskRun::factory()->create(['thread_id' => $test->child->id, 'yak_task_id' => $task->id, 'claude_account_id' => $test->account->id, 'turn_state' => TurnState::Completed]);

    return app(ThreadTurns::class)->start($task, 'Look at the export again.', null, null);
}

it('holds a turn back while the restore of the parent failed, and starts it once that was retried', function () {
    Exceptions::fake();
    $run = researchTurnBehindFailedRestore($this);
    $execCount = count($this->sandbox->calls);

    $this->travel(5)->minutes();
    app(ThreadTurns::class)->resumeWaiting();
    $this->artisan('yak:report-stuck-turns');

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending)
        ->and($run->account_slot_held_at)->toBeNull()
        ->and($this->child->fresh()->blocked_reason)->toBeNull()
        ->and($this->parent->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and($this->sandbox->calls)->toHaveCount($execCount);
    Exceptions::assertNotReported(TurnStuck::class);

    app(ThreadSandbox::class)->restore($this->parent->fresh());
    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('lets a person retry the restore of the parent while a research turn waits for it, but not while one runs', function () {
    Queue::fake();
    $run = researchTurnBehindFailedRestore($this);

    expect(app(ThreadRecovery::class)->retryRestore($this->parent->fresh()))->toBeTrue();

    $this->parent->fresh()->update(['restore_requested_at' => null]);
    $run->update(['turn_state' => TurnState::Running]);

    expect(app(ThreadRecovery::class)->retryRestore($this->parent->fresh()))->toBeFalse();
});

it('shows the failed restore of the parent on the page of the research sub-thread, only while its turn waits', function () {
    $revision = $this->child->fresh()->page_revision;
    $run = researchTurnBehindFailedRestore($this);

    $notice = ThreadNoticeData::for($this->child->fresh());

    expect($notice)->toMatchArray(['kind' => 'restore_failed', 'title' => 'Rebuilding the sandbox stopped at step 3', 'repo' => $this->parent->repo, 'branch' => 'yak/parent'])
        ->and($notice['body'])->toContain('main thread')
        ->and($notice['restoreSteps'][2]['status'])->toBe('failed')
        ->and($this->child->fresh()->page_revision)->toBeGreaterThan($revision);

    $run->update(['turn_state' => TurnState::Interrupted]);

    expect(ThreadNoticeData::for($this->child->fresh()))->toBeNull();
});

it('retries the restore of the parent when a person presses Retry on the research sub-thread', function () {
    Queue::fake();
    researchTurnBehindFailedRestore($this);

    $this->actingAs(User::factory()->create())->post(route('threads.restore.retry', $this->child))->assertSessionHas('success');

    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    Queue::assertPushed(RetryThreadRestoreJob::class, fn (RetryThreadRestoreJob $job): bool => $job->thread->is($this->parent));
});

it('builds the worktree under the sandbox home, where the runner user can create directories', function () {
    expect(ResearchChildRunner::worktreePath($this->child))->toStartWith('/home/yak/');
});

it('reports the sandbox error when the worktree cannot be built', function () {
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result(errorOutput: 'mkdir: cannot create directory: Permission denied', exitCode: 1));

    expect(fn () => $this->runner->prepare($this->child))->toThrow(RuntimeException::class, 'Permission denied');
});

it('clones another repository read-only instead of adding a worktree', function () {
    $other = Thread::factory()->child($this->parent)->create([
        'name' => 'elsewhere',
        'kind' => ThreadKind::Research,
        'repo' => 'acme/website',
        'claude_account_id' => $this->account->id,
    ]);

    $this->runner->prepare($other);

    $commands = collect($this->sandbox->calls)->filter(fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $this->parent->id)->pluck('arguments.command');
    $clone = $commands->first(fn (array $command): bool => str_contains((string) ($command[2] ?? ''), 'gh repo clone'));

    expect($clone[2])->toContain('gh repo clone')->toContain('chmod -R a-w')->not->toContain('worktree add')->not->toContain('git clone')
        ->and($clone[4])->toBe('/home/yak/research/elsewhere')
        ->and($clone[5])->toBe('acme/website');
});

it('widens the parent credentials before it clones another repository', function () {
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('install')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->is($this->parent)));
    $credentials->shouldReceive('ensureFresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);

    $other = Thread::factory()->child($this->parent)->create(['name' => 'elsewhere', 'kind' => ThreadKind::Research, 'repo' => 'acme/website', 'claude_account_id' => $this->account->id]);

    app(ResearchChildRunner::class)->prepare($other);
});

it('reports a failed clone in words the parent can act on', function () {
    $other = Thread::factory()->child($this->parent)->create(['name' => 'elsewhere', 'kind' => ThreadKind::Research, 'repo' => 'acme/website', 'claude_account_id' => $this->account->id]);
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result('', 'HTTP 404: Not Found', 1));

    expect(fn () => $this->runner->prepare($other))->toThrow(RuntimeException::class, 'Yak could not check out acme/website read-only');
});

it('starts a research child of another repository with user settings only', function () {
    $other = Thread::factory()->child($this->parent)->create(['name' => 'elsewhere', 'kind' => ThreadKind::Research, 'repo' => 'acme/website', 'claude_account_id' => $this->account->id, 'sandbox_container' => 'yak-thread-parent']);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('install');
    $credentials->shouldReceive('ensureFresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result("2: eth0    inet 10.0.0.7/24 scope global eth0\n"));
    app(ResearchChildRunner::class)->prepare($other);

    app(ThreadCommands::class)->startRunner($other->fresh(), $this->account, null, 'prompt');

    $start = collect(app(BrokerStreams::class)->commands("threads:{$other->id}"))->firstWhere('type', 'start_runner');

    expect($start['start']['settingSources'])->toBe(['user']);
});

it('judges a research child in its parent sandbox by the parent baseline and the parent flag, never by its own record', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => str_repeat('b', 64)], 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_changed_at' => null])->save();
    startedResearchChild($this);

    $start = collect(app(BrokerStreams::class)->commands("threads:{$this->child->id}"))->firstWhere('type', 'start_runner');
    $settingsReads = collect($this->sandbox->calls)->filter(fn (array $call): bool => $call['operation'] === 'exec' && str_contains(implode(' ', $call['arguments']['command']), 'settings'));

    expect(array_values((array) $start['start']['settingsBaseline']))->toContain(str_repeat('b', 64))
        ->and($start['start']['settingsChanged'])->toBeTrue()
        ->and($settingsReads)->toBeEmpty();
});

it('keeps project settings for a research child of the parent repository', function () {
    startedResearchChild($this);

    $start = collect(app(BrokerStreams::class)->commands("threads:{$this->child->id}"))->firstWhere('type', 'start_runner');

    expect($start['start']['settingSources'])->toBe(['user', 'project', 'local']);
});

it('moves the child to the server of the parent when the worktree is recreated', function () {
    $this->runner->prepare($this->child);
    $this->parent->update(['sandbox_host' => 'runner-1']);
    reachableServer('runner-1');

    $this->runner->refreshWorktree($this->child->fresh());

    expect($this->child->fresh()->sandbox_host)->toBe('runner-1');
});
