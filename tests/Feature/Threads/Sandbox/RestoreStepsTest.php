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
use App\Services\Datasets\DatasetClones;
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
    $this->directory = null;
    $this->sandbox = app(SandboxManager::class);
});

afterEach(function () {
    if ($this->directory !== null) {
        File::deleteDirectory($this->directory);
    }
});

function restoringThread(array $attributes = []): Thread
{
    return Thread::factory()->create([
        'repo' => 'acme/app',
        'branch' => 'yak/thread-branch',
        'sandbox_state' => ThreadSandboxState::Destroyed,
        'runner_state' => RunnerState::None,
        ...$attributes,
    ]);
}

/** The two checkout commands succeed, the setup script is there and ends with the given result. */
function restoreSetupScript(string $output = '', string $errorOutput = '', int $exitCode = 2): void
{
    $sandbox = app(SandboxManager::class);
    foreach ([Process::result(), Process::result(), Process::result(), Process::result($output, $errorOutput, $exitCode)] as $result) {
        $sandbox->queueExecResult($result);
    }
}

/** @return list<array{command: list<string>, stdin: ?string, env: array<string, string>}> */
function restoreExecutions(): array
{
    return array_values(array_column(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments'));
}

function restoreOperationCount(string $operation): int
{
    return count(array_keys(array_column(app(SandboxManager::class)->calls, 'operation'), $operation, true));
}

/** @return list<RestoreStepStatus> */
function restoreStatuses(Thread $thread): array
{
    return $thread->restoreSteps()->get()->pluck('status')->all();
}

function restoreLocalGit($test): LocalGitSandboxManager
{
    $test->directory = sys_get_temp_dir() . '/yak-restore-' . uniqid();
    mkdir($test->directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($test->directory);
    app()->instance(SandboxManager::class, $git);

    return $git;
}

test('a restore records seven steps, ends with the environment note and starts over the next time', function () {
    $thread = restoringThread(['wip_commit_sha' => str_repeat('a', 40)]);
    $thread->sessions()->create(['session_id' => 'sess-1', 'kind' => ThreadSessionKind::Main]);
    app()->instance(TouchedIgnoredFiles::class, Mockery::mock(TouchedIgnoredFiles::class, fn ($mock) => $mock->shouldReceive('missing')->with(Mockery::on(fn ($given) => $given->is($thread)), 'sess-1')->andReturn(['.env'])));

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    $steps = $thread->restoreSteps()->get();
    $done = RestoreStepStatus::Succeeded;
    $skipped = RestoreStepStatus::Skipped;
    $executions = restoreExecutions();
    expect($steps->pluck('step')->all())->toBe(RestoreStepName::cases())
        ->and($steps->pluck('position')->all())->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($steps->pluck('status')->all())->toBe([$done, $done, $done, $skipped, $skipped, $done, $done])
        ->and($steps->every(fn ($step) => $step->started_at !== null && $step->finished_at !== null))->toBeTrue()
        ->and($this->sync->restored)->toBe([$thread->id])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(end($executions)['stdin'])->toContain('Restored uncommitted work from the last WIP commit')
        ->toContain("## Missing gitignored files\n")
        ->toContain('- .env');

    $this->sandbox->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    expect(app(SandboxRestorer::class)->restore($thread->fresh()))->toBeTrue()
        ->and(restoreOperationCount('create'))->toBe(2)
        ->and($thread->restoreSteps()->count())->toBe(7);
});

test('only the setup script gets the build credentials, and its stored text never shows them', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NOVA_TOKEN' => 'secret-value']]);
    $thread = restoringThread();
    restoreSetupScript('using secret-value ok ' . str_repeat('x', 200000), 'https://user:hunter2@example.com/secret-value failed', 3);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse();

    $withEnv = array_values(array_filter(restoreExecutions(), fn (array $call): bool => $call['env'] !== []));
    $setup = $thread->restoreSteps()->get()[2];
    expect($withEnv)->toHaveCount(1)
        ->and($withEnv[0]['command'])->toBe(['bash', '.yak/setup.sh'])
        ->and($withEnv[0]['env'])->toBe(['NOVA_TOKEN' => 'secret-value'])
        ->and($setup->output)->toContain('using [redacted] ok')
        ->and($setup->output)->not->toContain('secret-value')
        ->and(strlen($setup->output))->toBe(65536)
        ->and($setup->error)->toBe('bash failed (exit 3)');
});

test('a URL with a password in the step output is stored without it', function () {
    $thread = restoringThread();
    restoreSetupScript('', 'fetch https://user:hunter2@example.com failed');

    app(SandboxRestorer::class)->restore($thread);

    expect($thread->restoreSteps()->get()[2]->output)->toContain('https://[redacted]@example.com')->not->toContain('hunter2');
});

test('a thread under the limits of a public repository runs its setup without credentials', function () {
    Repository::factory()->public()->create(['slug' => 'acme/app', 'build_credentials' => ['NOVA_TOKEN' => 'secret-value']]);
    $thread = restoringThread(['has_public_repo_limits' => true]);
    $this->mock(DatasetClones::class)->shouldIgnoreMissing()->shouldNotReceive('attach');

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(array_column(restoreExecutions(), 'command'))->toContain(['bash', '.yak/setup.sh'])
        ->and(json_encode($this->sandbox->calls))->not->toContain('secret-value');
});

test('a repository without a setup script skips that step', function () {
    $thread = restoringThread();
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result(exitCode: 1));

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(restoreStatuses($thread)[2])->toBe(RestoreStepStatus::Skipped)
        ->and(array_column(restoreExecutions(), 'command'))->not->toContain(['bash', '.yak/setup.sh']);
});

test('a failed step stops the restore, and a retry resumes there in the same sandbox', function () {
    $thread = restoringThread();
    restoreSetupScript();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    $done = RestoreStepStatus::Succeeded;
    $pending = RestoreStepStatus::Pending;
    expect($wake->ready)->toBeFalse()
        ->and($wake->restoring)->toBeFalse()
        ->and($wake->waitingForSlot)->toBeFalse()
        ->and(restoreStatuses($thread))->toBe([$done, $done, RestoreStepStatus::Failed, $pending, $pending, $pending, $pending])
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and($thread->fresh()->blocked_at)->not->toBeNull();

    expect(app(ThreadSandbox::class)->restore($thread->fresh()))->toBeTrue()
        ->and(restoreOperationCount('create'))->toBe(1)
        ->and(restoreOperationCount('start'))->toBe(1)
        ->and($thread->fresh()->blocked_reason)->toBeNull()
        ->and($thread->fresh()->blocked_at)->toBeNull()
        ->and($thread->restoreSteps()->count())->toBe(7)
        ->and(restoreStatuses($thread))->not->toContain(RestoreStepStatus::Failed)
        ->and(restoreStatuses($thread))->not->toContain(RestoreStepStatus::Pending);
});

test('a sandbox destroyed after a failed restore is created again', function () {
    $thread = restoringThread();
    restoreSetupScript();
    app(SandboxRestorer::class)->restore($thread);
    $this->sandbox->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(restoreOperationCount('create'))->toBe(2);
});

test('nothing restores while another operation holds the sandbox', function () {
    $thread = restoringThread();
    $lock = Cache::lock("thread-sandbox:{$thread->id}", 60);
    $lock->get();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->restoring)->toBeTrue()
        ->and($wake->ready)->toBeFalse()
        ->and(app(ThreadSandbox::class)->restore($thread))->toBeFalse()
        ->and(app(ThreadSandbox::class)->restoreIfNeeded($thread))->toBeNull()
        ->and($this->sandbox->calls)->toBe([]);

    expect(app(ThreadSandbox::class)->build($thread)->ready)->toBeFalse()
        ->and($this->sandbox->calls)->toBe([]);

    $lock->release();
});

test('a thread without a repository has nothing to restore', function () {
    $thread = restoringThread(['repo' => Thread::UNKNOWN_REPOSITORY]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and($this->sandbox->calls)->toBe([]);
});

test('a half-built sandbox is finished before it counts as awake, also when another block replaced the failure', function (ThreadSandboxState $state, string $method) {
    $thread = restoringThread();
    restoreSetupScript();
    app(ThreadSandbox::class)->ensureAwake($thread);

    if ($state === ThreadSandboxState::Stopped) {
        $this->sandbox->stop($thread, 1);
    }
    $thread->update(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    expect(app(ThreadSandbox::class)->{$method}($thread->fresh())->ready)->toBeTrue()
        ->and(restoreStatuses($thread)[5])->toBe(RestoreStepStatus::Succeeded)
        ->and($thread->fresh()->blocked_reason)->toBeNull();
})->with([ThreadSandboxState::Running, ThreadSandboxState::Stopped])->with(['ensureAwake', 'restoreIfNeeded']);

test('the steps of a failed restore are no reason to restore once Claude worked in the sandbox', function (int $minutes, int $restores) {
    $thread = restoringThread();
    restoreSetupScript();
    app(ThreadSandbox::class)->ensureAwake($thread);
    $thread->update(['blocked_reason' => null]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'agent_started_at' => now()->addMinutes($minutes)]);

    expect(app(ThreadSandbox::class)->ensureAwake($thread->fresh())->ready)->toBeTrue()
        ->and($this->sync->restored)->toHaveCount($restores);
})->with(['worked since' => [1, 0], 'worked only before' => [-1, 1]]);

test('a failed restore is not finished once the repository became public', function (ThreadBlockReason $reason) {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NPM_TOKEN' => 'npm-secret']]);
    $thread = restoringThread();
    restoreSetupScript();
    app(ThreadSandbox::class)->ensureAwake($thread);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    $thread->update(['blocked_reason' => $reason]);
    $this->sandbox->calls = [];

    app(ThreadSandbox::class)->ensureAwake($thread->fresh());

    expect(json_encode($this->sandbox->calls))->not->toContain('npm-secret')
        ->and(restoreStatuses($thread)[2])->toBe(RestoreStepStatus::Failed);
})->with(['the stop reached the thread' => ThreadBlockReason::RepositoryBecamePublic, 'the stop is still to come' => ThreadBlockReason::RestoreFailed]);

test('a half-built sandbox never replaces the stored session files when it is stopped or destroyed', function (string $end) {
    $thread = restoringThread();
    restoreSetupScript();
    app(ThreadSandbox::class)->ensureAwake($thread);

    app(ThreadSandbox::class)->{$end}($thread->fresh());

    expect($this->sync->synced)->toBe([])
        ->and($thread->fresh()->sandbox_state)->not->toBe(ThreadSandboxState::Running);

    app(ThreadSandbox::class)->restore($thread->fresh());
    app(ThreadSandbox::class)->{$end}($thread->fresh());

    expect($this->sync->synced)->toBe([$thread->id]);
})->with(['stop', 'destroy']);

test('a restore checks out the thread branch with its saved work and links the local path', function () {
    $git = restoreLocalGit($this);
    $link = "{$this->directory}/mapped/projects/app";
    $thread = restoringThread(['sandbox_state' => ThreadSandboxState::Running, 'branch' => $git->branch, 'local_repo_path' => $link, 'moved_worktrees' => [
        ['path' => 'wt/a1', 'branch' => 'worktree-agent-a1', 'head_sha' => $git->git(['rev-parse', 'main']), 'saved_branch' => null],
        ['path' => 'wt/a2', 'branch' => 'worktree-agent-a2', 'head_sha' => 'abc1234', 'saved_branch' => 'yak/saved'],
    ]]);
    file_put_contents("{$git->workspace}/work.txt", "in progress\n");
    app(WipPreserver::class)->preserve($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);
    $git->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    unlink("{$git->workspace}/work.txt");
    $git->git(['checkout', '-f', 'main'], $git->workspace);
    $git->git(['branch', '-D', $git->branch], $git->workspace);

    expect(app(SandboxRestorer::class)->restore($thread->fresh()))->toBeTrue()
        ->and(file_get_contents("{$git->workspace}/work.txt"))->toBe("in progress\n")
        ->and($git->git(['branch', '--show-current'], $git->workspace))->toBe($git->branch)
        ->and(file_exists("{$git->workspace}/wt/a1/README.md"))->toBeTrue()
        ->and($thread->restoreSteps()->where('step', RestoreStepName::CheckoutBranch)->value('output'))->toContain('Could not rebuild the subagent worktree wt/a2. Its work is on the branch yak/saved')
        ->and(readlink($link))->toBe('/workspace');
});

test('a branch that was never pushed starts from the checkout of the template', function () {
    $git = restoreLocalGit($this);
    $thread = restoringThread(['branch' => 'yak/never-pushed']);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and($git->git(['branch', '--show-current'], $git->workspace))->toBe('yak/never-pushed');
});

test('a fetch that fails stops the restore and keeps what is known about the worktrees', function () {
    $git = restoreLocalGit($this);
    $worktree = ['path' => 'wt/a1', 'branch' => 'worktree-agent-a1', 'head_sha' => 'abc1234', 'saved_branch' => 'yak/saved'];
    $thread = restoringThread(['branch' => $git->branch, 'moved_worktrees' => [$worktree]]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);
    $git->git(['remote', 'set-url', 'origin', '/nowhere'], $git->workspace);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and($thread->restoreSteps()->get()[1]->error)->toBe('git fetch failed (exit 128)');
    app(TeleportWorktrees::class)->save($thread->refresh());

    expect($thread->moved_worktrees)->toBe([[...$worktree, 'is_missing' => true]]);
});

test('a new sandbox that cannot start is destroyed and the restore stops there', function () {
    $sandbox = new class extends FakeSandboxManager
    {
        public function start(Thread $thread): void
        {
            throw new RuntimeException('forkstart failed');
        }
    };
    app()->instance(SandboxManager::class, $sandbox);
    $thread = restoringThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and(array_column($sandbox->calls, 'operation'))->toBe(['create', 'destroy'])
        ->and(restoreStatuses($thread)[0])->toBe(RestoreStepStatus::Failed);
});

test('a failed refresh command fails its step', function () {
    $thread = restoringThread();
    foreach ([Process::result(), Process::result(), Process::result(exitCode: 1), Process::result("refresh:\n  composer.lock: composer install\n"), Process::result("composer.lock\n"), Process::result('', 'boom', 3)] as $result) {
        $this->sandbox->queueExecResult($result);
    }

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and(restoreStatuses($thread)[3])->toBe(RestoreStepStatus::Failed);
});

test('a failure with a very long message still blocks the thread', function () {
    $this->mock(TeleportWorktrees::class)->shouldReceive('markMissing')->andThrow(new RuntimeException(str_repeat('é', 40_000)));
    $thread = restoringThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeFalse()
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and(strlen((string) $thread->restoreSteps()->first()->error))->toBeLessThanOrEqual(65535);
});
