<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\DatasetVersionStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    Process::fake();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandbox = app(SandboxManager::class);
    expect($this->sandbox)->toBeInstanceOf(FakeSandboxManager::class);
    $this->parent = Thread::factory()->create([
        'repo' => 'acme/widgets',
        'branch' => 'yak/parent',
        'sandbox_container' => 'yak-thread-parent',
        'sandbox_state' => ThreadSandboxState::Running,
    ]);
    $this->child = Thread::factory()->child($this->parent)->create([
        'kind' => ThreadKind::Implement,
        'branch' => 'yak/yak/parent/api',
    ]);
});

function stackExecArguments(FakeSandboxManager $sandbox, int $threadId): array
{
    return array_values(array_map(
        fn (array $call): array => $call['arguments'],
        array_filter($sandbox->calls, fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $threadId),
    ));
}

it('copies the parent sandbox and checks out the child branch', function () {
    app(ChildSandboxProvisioner::class)->provision($this->child);

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id), 'operation');
    $child = $this->child->fresh();

    expect($operations)->toBe(['copyFrom', 'start', 'exec'])
        ->and(stackExecArguments($this->sandbox, $this->child->id)[0]['command'])->toBe(['git', 'checkout', '-B', 'yak/yak/parent/api'])
        ->and($child->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($child->sandbox_container)->not->toBeNull()
        ->and($child->queued_for_slot_at)->toBeNull();
});

it('gives a copied sandbox the parent baseline from GitHub, and never one read from a sandbox', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => hash('sha256', '{}')], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('c', 40), 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $child = $this->child->fresh();
    $settingsReads = collect($this->sandbox->calls)->filter(fn (array $call): bool => $call['operation'] === 'exec' && str_contains(implode(' ', $call['arguments']['command']), 'settings'));

    expect($child->settings_baseline)->toBe(['project' => hash('sha256', '{}')])
        ->and($child->settings_baseline_content)->toBe('{}')
        ->and($child->settings_baseline_commit)->toBe(str_repeat('c', 40))
        ->and($child->settings_changed_at)->not->toBeNull()
        ->and($settingsReads)->toBeEmpty();
});

it('leaves a copied sandbox without a baseline when the parent has none from GitHub, so its first turn fetches its own', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_baseline_commit' => null])->save();
    $this->child->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();

    app(ChildSandboxProvisioner::class)->provision($this->child);

    expect($this->child->fresh()->settings_baseline)->toBeNull();
});

it('falls back to a fresh clone plus the parent diff when copyFrom fails', function () {
    $this->sandbox->failNextCopy();
    $this->sandbox->queueExecResult(Process::result("abc123\n"));
    $this->sandbox->queueExecResult(Process::result("src/a.php\n.env\n"));
    $this->sandbox->queueExecResult(Process::result("diff --git a/src/a.php b/src/a.php\n"));
    $this->sandbox->queueExecResult(Process::result("notes.txt\nid_rsa\n"));
    $this->sandbox->queueExecResult(Process::result('QUJD'));

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id && $call['operation'] !== 'exec'), 'operation');
    $parentExec = stackExecArguments($this->sandbox, $this->parent->id);
    $childExec = stackExecArguments($this->sandbox, $this->child->id);
    $apply = collect($childExec)->first(fn (array $call): bool => array_slice($call['command'], 0, 2) === ['git', 'apply']);
    $archive = collect($childExec)->first(fn (array $call): bool => $call['command'][0] === 'bash' && str_contains($call['command'][2] ?? '', 'tar -xf'));

    expect($operations)->toContain('create', 'start')
        ->and($parentExec[2]['command'])->toContain(':(exclude).env')
        ->and($parentExec[4]['stdin'])->toBe('notes.txt')
        ->and($apply['stdin'])->toBe("diff --git a/src/a.php b/src/a.php\n")
        ->and($archive['stdin'])->toBe('QUJD')
        ->and($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('never ships secret files in the fallback diff', function () {
    $this->sandbox->failNextCopy();
    $this->sandbox->queueExecResult(Process::result("abc123\n"));
    $this->sandbox->queueExecResult(Process::result("config/app.php\nconfig/credentials.json\nsecrets.yml\n"));
    $this->sandbox->queueExecResult(Process::result(''));
    $this->sandbox->queueExecResult(Process::result(".env.local\nid_ed25519\nserver.pem\n"));

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $parentExec = stackExecArguments($this->sandbox, $this->parent->id);

    expect($parentExec[2]['command'])->toContain(':(exclude)config/credentials.json', ':(exclude)secrets.yml')
        ->not->toContain(':(exclude)config/app.php')
        ->and($parentExec)->toHaveCount(4);
});

it('queues the child when the parent cannot wake up yet', function () {
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $this->sandbox->memoryBytes = 0;

    expect(app(ChildSandboxProvisioner::class)->canCopyParent($this->child))->toBeFalse();
    app(ChildSpawner::class)->start($this->child);

    $child = $this->child->fresh();

    expect($child->sandbox_state)->toBe(ThreadSandboxState::None)
        ->and($child->queued_for_slot_at)->not->toBeNull();
});

it('a part starts from the newest default branch and has opens_pull_request', function () {
    $this->child->forceFill(['opens_pull_request' => true])->save();
    Repository::factory()->create(['slug' => 'acme/widgets', 'default_branch' => 'trunk']);

    app(ChildSandboxProvisioner::class)->provision($this->child);

    // The copied disk holds the uncommitted changes of the parent, and git refuses to switch over them without force.
    expect(array_slice(array_column(stackExecArguments($this->sandbox, $this->child->id), 'command'), -3))->toBe([
        ['git', 'fetch', 'origin', 'trunk'],
        ['git', 'checkout', '--force', '-B', 'yak/yak/parent/api', 'origin/trunk'],
        ['git', 'clean', '-fd'],
    ]);
});

it('takes nothing of the parent for a part with its own pull request when the copy fails', function () {
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $this->sandbox->failNextCopy();

    app(ChildSandboxProvisioner::class)->provision($this->child);

    expect(stackExecArguments($this->sandbox, $this->parent->id))->toBe([])
        ->and(collect(stackExecArguments($this->sandbox, $this->child->id))->pluck('command')->last())->toBe(['git', 'checkout', '--force', '-B', 'yak/yak/parent/api', 'origin/main']);
});

it('restores a new sandbox once when a terminal opens while it is built', function () {
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $this->sandbox->failNextCopy();
    $sessions = new class($this->child) extends FakeSessionFileSync
    {
        public ?SandboxWake $wake = null;

        public function __construct(private Thread $child) {}

        public function restoreIntoSandbox(Thread $thread): void
        {
            parent::restoreIntoSandbox($thread);
            $this->wake ??= app(ThreadSandbox::class)->ensureAwake($this->child->fresh());
        }
    };
    app()->instance(SessionFileSync::class, $sessions);

    app(ChildSandboxProvisioner::class)->provision($this->child);

    expect($sessions->restored)->toBe([$this->child->id])
        ->and($sessions->wake->ready)->toBeFalse()
        ->and($sessions->wake->restoring)->toBeTrue()
        ->and(app(ThreadSandbox::class)->ensureAwake($this->child->fresh())->ready)->toBeTrue();
});

it('lets a part with its own pull request fetch its own settings baseline, as it starts from the newest default branch', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_baseline_commit' => str_repeat('c', 40), 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $this->sandbox->failNextCopy();

    app(ChildSandboxProvisioner::class)->provision($this->child);

    expect($this->child->fresh())->settings_baseline->toBeNull()->settings_baseline_commit->toBeNull()->settings_changed_at->toBeNull();
});

it('says what git said and starts from nothing at the next try', function () {
    $this->sandbox->queueExecResult(Process::result(errorOutput: 'error: Your local changes would be overwritten by checkout', exitCode: 1));

    expect(fn () => app(ChildSandboxProvisioner::class)->provision($this->child))->toThrow(RuntimeException::class, 'git checkout failed (exit 1) error: Your local changes would be overwritten by checkout');

    $this->child->refresh()->forceFill(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()])->save();
    app(ChildSandboxProvisioner::class)->provision($this->child);

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id && $call['operation'] !== 'exec'), 'operation');

    expect($operations)->toBe(['copyFrom', 'start', 'destroy', 'copyFrom', 'start'])
        ->and($this->child->fresh())->sandbox_state->toBe(ThreadSandboxState::Running)->blocked_reason->toBeNull()->blocked_at->toBeNull();
});

it('never removes the sandbox of a sub-thread that had a turn', function () {
    $this->child->forceFill(['sandbox_container' => 'yak-thread-worked', 'sandbox_state' => ThreadSandboxState::Running])->save();
    TaskRun::factory()->create(['thread_id' => $this->child->id]);

    rescue(fn () => app(ChildSandboxProvisioner::class)->provision($this->child), report: false);

    expect(array_column($this->sandbox->calls, 'operation'))->not->toContain('destroy');
});

it('never removes the sandbox of a sub-thread that a person took over', function () {
    $this->child->forceFill(['sandbox_container' => 'yak-thread-taken', 'sandbox_state' => ThreadSandboxState::Running, 'taken_over_at' => now()])->save();

    rescue(fn () => app(ChildSandboxProvisioner::class)->provision($this->child), report: false);

    expect(array_column($this->sandbox->calls, 'operation'))->not->toContain('destroy');
});

it('removes what a copy that was cut off left behind', function () {
    $sandbox = Mockery::mock(IncusThreadSandboxManager::class, [app(IncusSandboxManager::class), app(SandboxServers::class)])->makePartial();
    $sandbox->shouldReceive('copyFrom')->once()->andThrow(new RuntimeException('The command timed out'));
    app()->instance(SandboxManager::class, $sandbox);
    $this->child->forceFill(['opens_pull_request' => true])->save();

    rescue(fn () => app(ChildSandboxProvisioner::class)->provision($this->child), report: false);

    Process::assertRan(fn ($process): bool => $process->command === ['incus', 'delete', "yak-thread-{$this->child->id}", '--force']);
});

function parentWithData(Thread $parent): void
{
    config(['yak.sandbox.incus_pool' => 'tank']);
    $repository = Repository::factory()->create(['slug' => $parent->repo]);
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-widgets', 'mount_path' => '/data/geo']);
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);
    Process::fake();
    app(DatasetClones::class)->attach($parent, $repository, 'yak-thread-parent');
    Process::swap(new ProcessFactory);
    Process::fake();
}

it('takes the parent data disk off the copy before it starts and gives the child its own clone of the parent snapshot', function () {
    parentWithData($this->parent);

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $commands = ranProcessCommands();
    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id), 'operation');

    expect($commands[0])->toBe("incus config device remove yak-thread-{$this->child->id} data")
        ->and($commands[2])->toContain("tank/yak-data-widgets/v1 tank/yak-clone-thread-{$this->child->id}")
        ->and(DatasetClone::where('owner_id', $this->child->id)->where('owner_type', Thread::class)->exists())->toBeTrue()
        ->and($operations)->toContain('copyFrom')->toContain('start');
});

it('copies without data when the parent has none, with no incus command', function () {
    app(ChildSandboxProvisioner::class)->provision($this->child);

    expect(DatasetClone::count())->toBe(0);
});

it('destroys the copy and falls back to a fresh sandbox when the parent disk cannot be removed', function () {
    parentWithData($this->parent);
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_contains(implode(' ', $process->command), 'device remove') ? Process::result(errorOutput: 'busy', exitCode: 1) : Process::result());

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id), 'operation');
    expect($operations)->toContain('destroy')->toContain('create')
        ->and(array_search('destroy', $operations, true))->toBeLessThan(array_search('start', $operations, true));
});

it('has the server of the parent on the child before the copy, and drops it when the child is rebuilt from the template', function () {
    reachableServer('runner-1');
    $this->parent->forceFill(['sandbox_host' => 'runner-1'])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $hostDuringCopy = null;
    $sandbox = Mockery::mock(IncusThreadSandboxManager::class, [app(IncusSandboxManager::class), app(SandboxServers::class)])->makePartial();
    $sandbox->shouldReceive('copyFrom')->once()->andReturnUsing(function (Thread $parent, Thread $child) use (&$hostDuringCopy): void {
        $hostDuringCopy = $child->fresh()->sandbox_host;

        throw new RuntimeException('The command timed out');
    });
    app()->instance(SandboxManager::class, $sandbox);

    rescue(fn () => app(ChildSandboxProvisioner::class)->provision($this->child), report: false);

    expect($hostDuringCopy)->toBe('runner-1')
        ->and($this->child->fresh()->sandbox_host)->toBeNull();
});

it('keeps the server of the parent on a copied child', function () {
    $this->parent->forceFill(['sandbox_host' => 'runner-1'])->save();
    Process::swap(new ProcessFactory);
    Process::fake(fn () => Process::result(errorOutput: 'Error: Instance not found', exitCode: 1));

    app(ChildSandboxProvisioner::class)->provision($this->child);

    $operations = array_column(array_filter($this->sandbox->calls, fn (array $call): bool => $call['threadId'] === $this->child->id), 'operation');
    expect($this->child->fresh()->sandbox_host)->toBe('runner-1')
        ->and($operations)->toBe(['copyFrom', 'start', 'exec']);
});

it('remembers a copy on another server that could not be deleted, and queues the child', function () {
    reachableServer('runner-1');
    $this->parent->forceFill(['sandbox_host' => 'runner-1'])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $sandbox = Mockery::mock(IncusThreadSandboxManager::class, [app(IncusSandboxManager::class), app(SandboxServers::class)])->makePartial();
    $sandbox->shouldReceive('copyFrom')->once()->andThrow(new RuntimeException('The command timed out'));
    $built = 0;
    $sandbox->shouldReceive('create')->andReturnUsing(function () use (&$built): void {
        $built++;

        throw new RuntimeException('stop here');
    });
    app()->instance(SandboxManager::class, $sandbox);
    $isDown = true;
    Process::swap(new ProcessFactory);
    Process::fake(function () use (&$isDown) {
        return $isDown ? Process::result(errorOutput: 'Error: connection refused', exitCode: 1) : Process::result();
    });

    app(ChildSandboxProvisioner::class)->provision($this->child);
    // The next try stops at the same copy.
    app(ChildSandboxProvisioner::class)->provision($this->child->refresh());

    $child = $this->child->fresh();
    expect($child->sandbox_host)->toBe('runner-1')
        ->and($child->sandbox_container)->toBe("yak-thread-{$child->id}")
        ->and($child->queued_for_slot_at)->not->toBeNull()
        ->and($built)->toBe(0);

    $isDown = false;
    $sandbox->shouldReceive('copyFrom')->once()->andThrow(new RuntimeException('stop here'));
    rescue(fn () => app(ChildSandboxProvisioner::class)->provision($child), report: false);

    Process::assertRan(fn ($process): bool => $process->command === ['incus', 'delete', "runner-1:yak-thread-{$child->id}", '--force']);
    expect($this->child->fresh()->sandbox_host)->toBeNull()
        ->and($built)->toBe(1);
});
