<?php

use App\Enums\GitHubVisibility;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSessionKind;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\TouchedIgnoredFiles;
use App\Services\Threads\WipPreserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function () {
    $this->sync = new FakeSessionFileSync;
    app()->instance(SessionFileSync::class, $this->sync);
    $this->restoreTempDir = null;
});

afterEach(function () {
    if ($this->restoreTempDir !== null) {
        File::deleteDirectory($this->restoreTempDir);
    }
});

function destroyedThread(array $attributes = []): Thread
{
    return Thread::factory()->create([
        'repo' => 'acme/app',
        'branch' => 'yak/thread-branch',
        'sandbox_state' => ThreadSandboxState::Destroyed,
        'runner_state' => RunnerState::None,
        ...$attributes,
    ]);
}

/** Queues successful results for the two checkout commands and the setup.sh presence check. */
function queueThroughSetupCheck(FakeSandboxManager $sandbox, int $setupCheckExit = 0): void
{
    $sandbox->queueExecResult(Process::result());
    $sandbox->queueExecResult(Process::result());
    $sandbox->queueExecResult(Process::result(exitCode: $setupCheckExit));
}

function stepStatuses(Thread $thread): array
{
    return $thread->restoreSteps()->get()->mapWithKeys(fn ($step) => [$step->step->value => $step->status])->all();
}

function useLocalGit($test): LocalGitSandboxManager
{
    $test->restoreTempDir = sys_get_temp_dir() . '/yak-restore-' . uniqid();
    mkdir($test->restoreTempDir, 0777, true);
    $git = LocalGitSandboxManager::withRepository($test->restoreTempDir);
    app()->instance(SandboxManager::class, $git);

    return $git;
}

test('seven steps are recorded in order', function () {
    $thread = destroyedThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    $steps = $thread->restoreSteps()->get();
    expect($steps->pluck('step')->all())->toBe(RestoreStepName::cases())
        ->and($steps->pluck('position')->all())->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($steps->pluck('status')->all())->toBe([
            RestoreStepStatus::Succeeded, RestoreStepStatus::Succeeded, RestoreStepStatus::Succeeded,
            RestoreStepStatus::Skipped, RestoreStepStatus::Skipped, RestoreStepStatus::Succeeded, RestoreStepStatus::Succeeded,
        ])
        ->and($steps->every(fn ($step) => $step->started_at !== null && $step->finished_at !== null))->toBeTrue()
        ->and($this->sync->restored)->toBe([$thread->id])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

test('restore checks out the branch and sees the wip commit', function () {
    $git = useLocalGit($this);
    $thread = destroyedThread(['sandbox_state' => ThreadSandboxState::Running, 'branch' => $git->branch]);
    file_put_contents("{$git->workspace}/work.txt", "in progress\n");
    app(WipPreserver::class)->preserve($thread);

    $git->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $git->git(['checkout', 'main'], $git->workspace);
    $git->git(['branch', '-D', $git->branch], $git->workspace);
    expect(file_exists("{$git->workspace}/work.txt"))->toBeFalse();

    expect(app(SandboxRestorer::class)->restore($thread->fresh()))->toBeTrue()
        ->and(file_get_contents("{$git->workspace}/work.txt"))->toBe("in progress\n")
        ->and($git->git(['branch', '--show-current'], $git->workspace))->toBe($git->branch);
});

test('a branch that was never pushed starts from the template checkout', function () {
    $git = useLocalGit($this);
    $thread = destroyedThread(['branch' => 'yak/never-pushed']);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and($git->git(['branch', '--show-current'], $git->workspace))->toBe('yak/never-pushed');
});

test('the worktree of a moved subagent is rebuilt with the sandbox', function () {
    $git = useLocalGit($this);
    $thread = destroyedThread(['branch' => $git->branch, 'moved_worktrees' => [
        ['path' => 'wt/a1', 'branch' => 'worktree-agent-a1', 'head_sha' => $git->git(['rev-parse', 'main']), 'saved_branch' => null],
        ['path' => 'wt/a2', 'branch' => 'worktree-agent-a2', 'head_sha' => 'abc1234', 'saved_branch' => 'yak/saved'],
    ]]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(file_exists("{$git->workspace}/wt/a1/README.md"))->toBeTrue()
        ->and($thread->restoreSteps()->where('step', RestoreStepName::CheckoutBranch)->value('output'))->toContain('Could not rebuild the subagent worktree wt/a2. Its work is on the branch yak/saved');
});

test('a restore that stops before the worktrees keeps what is known about them', function () {
    $git = useLocalGit($this);
    $worktree = ['path' => 'wt/a1', 'branch' => 'worktree-agent-a1', 'head_sha' => 'abc1234', 'saved_branch' => 'yak/saved'];
    $thread = destroyedThread(['branch' => $git->branch, 'moved_worktrees' => [$worktree]]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);
    $git->git(['remote', 'set-url', 'origin', '/nowhere'], $git->workspace);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse();
    app(TeleportWorktrees::class)->save($thread->refresh());

    expect($thread->moved_worktrees)->toBe([[...$worktree, 'is_missing' => true]]);
});

test('setup script runs with build credentials in env only', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NOVA_TOKEN' => 'secret-value']]);
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);

    app(SandboxRestorer::class)->restore($thread);

    $exec = array_column(array_filter($sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments');
    $withEnv = array_values(array_filter($exec, fn (array $call): bool => $call['env'] !== []));

    expect($withEnv)->toHaveCount(1)
        ->and($withEnv[0]['command'])->toBe(['bash', '.yak/setup.sh'])
        ->and($withEnv[0]['env'])->toBe(['NOVA_TOKEN' => 'secret-value']);
});

test('a repo without a setup script skips that step', function () {
    $thread = destroyedThread();
    queueThroughSetupCheck(app(SandboxManager::class), setupCheckExit: 1);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(stepStatuses($thread)[RestoreStepName::RunSetupScript->value])->toBe(RestoreStepStatus::Skipped);
});

test('a failed setup script marks step three failed and stops', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('npm ERR', 'boom', 2));

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse();

    $steps = $thread->restoreSteps()->get();
    expect($steps->pluck('status')->all())->toBe([
        RestoreStepStatus::Succeeded, RestoreStepStatus::Succeeded, RestoreStepStatus::Failed,
        RestoreStepStatus::Pending, RestoreStepStatus::Pending, RestoreStepStatus::Pending, RestoreStepStatus::Pending,
    ])
        ->and($steps[2]->error)->toContain('exit 2')
        ->and($steps[2]->output)->toContain('boom')
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed);
});

test('retry resumes at the failed step without recreating the sandbox', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(SandboxRestorer::class)->restore($thread);

    $thread->refresh();
    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    $operations = array_column($sandbox->calls, 'operation');
    expect(array_count_values($operations)['create'])->toBe(1)
        ->and(array_count_values($operations)['start'])->toBe(1)
        ->and($thread->restoreSteps()->count())->toBe(7);
});

test('a sandbox destroyed after a failed restore is created again', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(SandboxRestorer::class)->restore($thread);
    $sandbox->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(array_count_values(array_column($sandbox->calls, 'operation'))['create'])->toBe(2);
});

test('retry success clears restore failed', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(SandboxRestorer::class)->restore($thread);

    app(SandboxRestorer::class)->restore($thread->fresh());

    $fresh = $thread->fresh();
    expect($fresh->blocked_reason)->toBeNull()->and($fresh->blocked_at)->toBeNull()
        ->and(array_unique(array_map(fn ($status) => $status->value, stepStatuses($fresh))))->not->toContain('failed', 'pending');
});

test('a finished restore starts over the next time', function () {
    $thread = destroyedThread();
    app(SandboxRestorer::class)->restore($thread);
    app(SandboxManager::class)->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    app(SandboxRestorer::class)->restore($thread->fresh());

    expect(array_column(app(SandboxManager::class)->calls, 'operation'))->toContain('create')
        ->and(array_count_values(array_column(app(SandboxManager::class)->calls, 'operation'))['create'])->toBe(2)
        ->and($thread->restoreSteps()->count())->toBe(7);
});

test('local path symlink is created when a local path exists', function () {
    $git = useLocalGit($this);
    $link = "{$this->restoreTempDir}/mapped/projects/app";
    $thread = destroyedThread(['branch' => $git->branch, 'local_repo_path' => $link]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(is_link($link))->toBeTrue()
        ->and(readlink($link))->toBe('/workspace');
});

test('environment note is written last', function () {
    $thread = destroyedThread(['wip_commit_sha' => str_repeat('a', 40)]);
    $sandbox = app(SandboxManager::class);

    app(SandboxRestorer::class)->restore($thread);

    $exec = array_values(array_column(array_filter($sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments'));
    $last = end($exec);

    expect($last['command'][0])->toBe('sh')
        ->and($last['stdin'])->toContain('Restored uncommitted work from the last WIP commit');
});

test('step output never contains build credential values', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NOVA_TOKEN' => 'secret-value']]);
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('using secret-value ok', 'https://user:secret-value@example.com failed', 3));

    app(SandboxRestorer::class)->restore($thread);

    $setup = $thread->restoreSteps()->get()[2];
    expect($setup->output)->toContain('[redacted]')->not->toContain('secret-value')
        ->and($setup->error)->not->toContain('secret-value');
});

test('step output is truncated to 64 KB', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result(str_repeat('x', 200000)));

    app(SandboxRestorer::class)->restore($thread);

    expect(strlen($thread->restoreSteps()->get()[2]->output))->toBeLessThanOrEqual(65536);
});

test('ensure awake for a destroyed sandbox restores then reports ready', function () {
    $thread = destroyedThread();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeTrue()->and($wake->restoring)->toBeFalse()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->restoreSteps()->count())->toBe(7);
});

test('ensure awake reports a failed restore as neither ready nor restoring', function () {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeFalse()->and($wake->restoring)->toBeFalse()->and($wake->waitingForSlot)->toBeFalse();

    expect(app(ThreadSandbox::class)->restore($thread->fresh()))->toBeTrue();
});

test('a half-built sandbox is finished before it counts as awake, also when another block replaced the failed restore', function (ThreadSandboxState $state, string $wake) {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(ThreadSandbox::class)->ensureAwake($thread);

    if ($state === ThreadSandboxState::Stopped) {
        $sandbox->stop($thread, 1);
    }
    $thread->update(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    expect(app(ThreadSandbox::class)->{$wake}($thread->fresh())->ready)->toBeTrue()
        ->and(stepStatuses($thread)['restore_session_files'])->toBe(RestoreStepStatus::Succeeded)
        ->and($thread->fresh()->blocked_reason)->toBeNull();
})->with([ThreadSandboxState::Running, ThreadSandboxState::Stopped])->with(['ensureAwake', 'restoreIfNeeded']);

test('steps that a failed restore left are no reason to restore once Claude worked in the sandbox', function (string $agentStartedAt, int $restoredTimes) {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(ThreadSandbox::class)->ensureAwake($thread);
    $thread->update(['blocked_reason' => null]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'agent_started_at' => now()->modify($agentStartedAt)]);

    expect(app(ThreadSandbox::class)->ensureAwake($thread->fresh())->ready)->toBeTrue()
        ->and($this->sync->restored)->toHaveCount($restoredTimes);
})->with(['worked since' => ['+1 minute', 0], 'worked only before' => ['-1 minute', 1]]);

test('a terminal does not finish a failed restore once the repository became public', function (ThreadBlockReason $reason) {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NPM_TOKEN' => 'npm-secret']]);
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(ThreadSandbox::class)->ensureAwake($thread);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    $thread->update(['blocked_reason' => $reason]);
    $sandbox->calls = [];

    app(ThreadSandbox::class)->ensureAwake($thread->fresh());

    expect(json_encode($sandbox->calls))->not->toContain('npm-secret')
        ->and(stepStatuses($thread)['run_setup_script'])->toBe(RestoreStepStatus::Failed);
})->with(['the stop reached the thread' => ThreadBlockReason::RepositoryBecamePublic, 'the stop is still to come' => ThreadBlockReason::RestoreFailed]);

test('a half-built sandbox never replaces the stored session files when it is stopped or destroyed', function (string $end) {
    $thread = destroyedThread();
    $sandbox = app(SandboxManager::class);
    queueThroughSetupCheck($sandbox);
    $sandbox->queueExecResult(Process::result('', 'boom', 2));
    app(ThreadSandbox::class)->ensureAwake($thread);

    app(ThreadSandbox::class)->{$end}($thread->fresh());

    expect($this->sync->synced)->toBe([])
        ->and($thread->fresh()->sandbox_state)->not->toBe(ThreadSandboxState::Running);

    app(ThreadSandbox::class)->restore($thread->fresh());
    app(ThreadSandbox::class)->{$end}($thread->fresh());

    expect($this->sync->synced)->toBe([$thread->id]);
})->with(['stop', 'destroy']);

test('ensure awake during a restore reports restoring', function () {
    $thread = destroyedThread();
    $lock = Cache::lock("thread-sandbox:{$thread->id}", 60);
    $lock->get();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->restoring)->toBeTrue()->and($wake->ready)->toBeFalse()
        ->and(app(SandboxManager::class)->calls)->toBe([]);

    $lock->release();
});

test('environment note lists gitignored files the conversation touched', function () {
    $thread = destroyedThread();
    $thread->sessions()->create(['session_id' => 'sess-1', 'kind' => ThreadSessionKind::Main]);
    app()->instance(TouchedIgnoredFiles::class, Mockery::mock(TouchedIgnoredFiles::class, fn ($mock) => $mock->shouldReceive('missing')->once()->with(Mockery::on(fn ($t) => $t->is($thread)), 'sess-1')->andReturn(['.env'])));
    $sandbox = app(SandboxManager::class);

    app(SandboxRestorer::class)->restore($thread);

    $exec = array_values(array_column(array_filter($sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments'));

    expect(end($exec)['stdin'])->toContain('## Missing gitignored files')->toContain('- .env');
});

test('a failure with a very long message still blocks the thread', function () {
    $this->mock(TeleportWorktrees::class)->shouldReceive('markMissing')->andThrow(new RuntimeException(str_repeat('é', 40_000)));
    $thread = destroyedThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and(strlen((string) $thread->restoreSteps()->first()->error))->toBeLessThanOrEqual(65535);
});
