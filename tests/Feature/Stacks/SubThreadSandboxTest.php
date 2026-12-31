<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\DatasetVersionStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ThreadActionRefused;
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
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

beforeEach(function () {
    Process::fake();
    $this->sandbox = app(SandboxManager::class);
    $this->parent = stackLifeParent();
    $this->child = Thread::factory()->child($this->parent)->create(['branch' => 'yak/parent/api']);
});

function stackLifeProvision(Thread $child): void
{
    app(ChildSandboxProvisioner::class)->provision($child);
}

/** @return list<string> the operations on the sandbox of a thread */
function stackLifeOperations(Thread $thread, bool $withExec = true): array
{
    $calls = array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['threadId'] === $thread->id && ($withExec || $call['operation'] !== 'exec'));

    return array_values(array_column($calls, 'operation'));
}

/** @return list<array<string, mixed>> the arguments of each command run in the sandbox of a thread */
function stackLifeCommands(Thread $thread): array
{
    $calls = array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $thread->id);

    return array_values(array_map(fn (array $call): array => $call['arguments'], $calls));
}

function stackLifeIncusManager(): IncusThreadSandboxManager
{
    $sandbox = Mockery::mock(IncusThreadSandboxManager::class, [app(IncusSandboxManager::class), app(SandboxServers::class)])->makePartial();
    app()->instance(SandboxManager::class, $sandbox);

    return $sandbox;
}

it('copies the sandbox of the parent with its GitHub baseline and checks out the own branch', function () {
    $this->parent->forceFill(['sandbox_host' => 'runner-1', 'settings_baseline' => ['project' => 'hash'], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('c', 40), 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    Process::swap(new ProcessFactory);
    Process::fake(fn () => Process::result(errorOutput: 'Error: Instance not found', exitCode: 1));

    stackLifeProvision($this->child);

    $child = $this->child->fresh();
    expect(stackLifeOperations($this->child))->toBe(['copyFrom', 'start', 'exec'])
        ->and(stackLifeCommands($this->child)[0]['command'])->toBe(['git', 'checkout', '-B', 'yak/parent/api'])
        ->and($child->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($child->sandbox_container)->toBe("yak-thread-{$child->id}")
        ->and($child->sandbox_host)->toBe('runner-1')
        ->and($child->queued_for_slot_at)->toBeNull()
        ->and($child->settings_baseline)->toBe(['project' => 'hash'])
        ->and($child->settings_baseline_content)->toBe('{}')
        ->and($child->settings_baseline_commit)->toBe(str_repeat('c', 40))
        ->and($child->settings_changed_at)->not->toBeNull()
        ->and(DatasetClone::query()->count())->toBe(0);
});

it('leaves a copy without a baseline when the parent has none from GitHub', function () {
    $this->parent->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_baseline_commit' => null])->save();
    $this->child->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();

    stackLifeProvision($this->child);

    expect($this->child->fresh()->settings_baseline)->toBeNull();
});

it('builds a fresh sandbox with the uncommitted changes of the parent when the copy fails, without any secret file', function () {
    $this->sandbox->failNextCopy();
    foreach (["abc123\n", "src/a.php\n.env\nconfig/credentials.json\nsecrets.yml\n", "diff --git a/src/a.php b/src/a.php\n", "notes.txt\n.env.local\nid_ed25519\nserver.pem\n", 'QUJD'] as $output) {
        $this->sandbox->queueExecResult(Process::result($output));
    }

    stackLifeProvision($this->child);

    $parentCommands = stackLifeCommands($this->parent);
    $childCommands = collect(stackLifeCommands($this->child));

    expect(stackLifeOperations($this->child, withExec: false))->toContain('create')->toContain('start')
        ->and($parentCommands[2]['command'])->toContain(':(exclude).env')->toContain(':(exclude)config/credentials.json')->toContain(':(exclude)secrets.yml')
        ->not->toContain(':(exclude)src/a.php')
        ->and($parentCommands[4]['stdin'])->toBe('notes.txt')
        ->and($childCommands->first(fn (array $call): bool => $call['command'] === ['git', 'checkout', '-B', 'yak/parent/api', 'abc123']))->not->toBeNull()
        ->and($childCommands->first(fn (array $call): bool => array_slice($call['command'], 0, 2) === ['git', 'apply'])['stdin'])->toBe("diff --git a/src/a.php b/src/a.php\n")
        ->and($childCommands->first(fn (array $call): bool => str_contains($call['command'][2] ?? '', 'tar -xf'))['stdin'])->toBe('QUJD')
        ->and($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('starts a part with its own pull request from the newest default branch and nothing else of the parent', function (bool $copyFails) {
    $this->parent->forceFill(['settings_baseline_commit' => str_repeat('c', 40), 'settings_changed_at' => now()])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    Repository::query()->where('slug', 'acme/widgets')->update(['default_branch' => 'trunk']);
    $copyFails && $this->sandbox->failNextCopy();

    stackLifeProvision($this->child);

    // The copied disk holds the uncommitted changes of the parent, and git refuses to switch over them without force.
    $commands = array_column(stackLifeCommands($this->child), 'command');
    $checkout = [['git', 'fetch', 'origin', 'trunk'], ['git', 'checkout', '--force', '-B', 'yak/parent/api', 'origin/trunk']];

    expect(array_slice($commands, $copyFails ? -2 : -3))->toBe($copyFails ? $checkout : [...$checkout, ['git', 'clean', '-fd']])
        ->and(stackLifeCommands($this->parent))->toBe([])
        ->and($this->child->fresh()->settings_baseline)->toBeNull()
        ->and($this->child->fresh()->settings_baseline_commit)->toBeNull()
        ->and($this->child->fresh()->settings_changed_at === null)->toBe($copyFails);
})->with(['copied' => false, 'copy failed' => true]);

it('copies nothing of a parent whose repository became public, and waits while that is unknown', function () {
    $repository = Repository::query()->where('slug', 'acme/widgets')->sole();
    $repository->update(['github_visibility' => null]);

    stackLifeProvision($this->child);

    expect($this->sandbox->calls)->toBe([])
        ->and($this->child->fresh()->queued_for_slot_at)->not->toBeNull();

    $repository->update(['github_visibility' => 'public']);

    expect(fn () => stackLifeProvision($this->child->fresh()))->toThrow(ThreadActionRefused::class)
        ->and($this->sandbox->calls)->toBe([]);
});

it('queues the sub-thread while its parent cannot wake', function () {
    $this->parent->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $this->sandbox->memoryBytes = 0;

    expect(app(ChildSandboxProvisioner::class)->canCopyParent($this->child))->toBeFalse();
    app(ChildSpawner::class)->start($this->child);

    expect($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::None)
        ->and($this->child->fresh()->queued_for_slot_at)->not->toBeNull();
});

it('waits for a repository template that is being rebuilt', function () {
    $this->mock(RepositoryTemplateDrift::class)->shouldReceive('mustWait')->andReturnTrue();
    $this->sandbox->failNextCopy();

    stackLifeProvision($this->child);

    expect($this->child->fresh()->queued_for_slot_at)->not->toBeNull()
        ->and($this->child->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository)
        ->and(stackLifeOperations($this->child))->toBe([]);
});

it('never builds a sandbox of its own for a research sub-thread', function () {
    $this->child->update(['kind' => ThreadKind::Research]);

    expect(fn () => stackLifeProvision($this->child))->toThrow(LogicException::class);
});

it('says what git said, and starts from nothing at the next try', function () {
    $this->sandbox->queueExecResult(Process::result(errorOutput: 'error: Your local changes would be overwritten by checkout', exitCode: 1));

    expect(fn () => stackLifeProvision($this->child))->toThrow(RuntimeException::class, 'git checkout failed (exit 1) error: Your local changes would be overwritten by checkout');

    $this->child->refresh()->forceFill(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()])->save();
    stackLifeProvision($this->child);

    expect(stackLifeOperations($this->child, withExec: false))->toBe(['copyFrom', 'start', 'destroy', 'copyFrom', 'start'])
        ->and($this->child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($this->child->fresh()->blocked_reason)->toBeNull()
        ->and($this->child->fresh()->blocked_at)->toBeNull();
});

it('destroys the new copy when it cannot start', function () {
    $sandbox = Mockery::mock($this->sandbox)->makePartial();
    $sandbox->shouldReceive('copyFrom')->once();
    $sandbox->shouldReceive('start')->once()->andThrow(new RuntimeException('No space left'));
    $sandbox->shouldReceive('destroy')->once();
    app()->instance(SandboxManager::class, $sandbox);

    expect(fn () => stackLifeProvision($this->child))->toThrow(RuntimeException::class, 'No space left');
});

it('never destroys a sandbox that holds work or belongs to another thread too', function (string $why) {
    $this->child->forceFill(['sandbox_container' => $why === 'shared' ? 'yak-thread-parent' : 'yak-thread-worked', 'sandbox_state' => ThreadSandboxState::Running, 'taken_over_at' => $why === 'taken over' ? now() : null])->save();
    $why === 'had a turn' && TaskRun::factory()->create(['thread_id' => $this->child->id]);

    rescue(fn () => stackLifeProvision($this->child), report: false);

    expect(in_array('destroy', array_column($this->sandbox->calls, 'operation'), true))->toBeFalse();
})->with(['had a turn', 'taken over', 'shared']);

it('has the server of the parent on the child during the copy, and removes what a cut off copy left', function () {
    reachableServer('runner-1');
    $this->parent->forceFill(['sandbox_host' => 'runner-1'])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $hostDuringCopy = null;
    stackLifeIncusManager()->shouldReceive('copyFrom')->once()->andReturnUsing(function (Thread $parent, Thread $child) use (&$hostDuringCopy): void {
        $hostDuringCopy = $child->fresh()->sandbox_host;

        throw new RuntimeException('The command timed out');
    });

    rescue(fn () => stackLifeProvision($this->child), report: false);

    expect($hostDuringCopy)->toBe('runner-1')
        ->and($this->child->fresh()->sandbox_host)->toBe('local');
    Process::assertRan(fn ($process): bool => $process->command === ['incus', 'delete', "runner-1:yak-thread-{$this->child->id}", '--force']);
});

it('remembers a copy on another server that could not be deleted, and tries again later', function () {
    reachableServer('runner-1');
    $this->parent->forceFill(['sandbox_host' => 'runner-1'])->save();
    $this->child->forceFill(['opens_pull_request' => true])->save();
    $sandbox = stackLifeIncusManager();
    $sandbox->shouldReceive('copyFrom')->once()->andThrow(new RuntimeException('The command timed out'));
    $built = 0;
    $sandbox->shouldReceive('create')->andReturnUsing(function () use (&$built): void {
        $built++;

        throw new RuntimeException('stop here');
    });
    $isDown = true;
    Process::swap(new ProcessFactory);
    Process::fake(function () use (&$isDown) {
        return $isDown ? Process::result(errorOutput: 'Error: connection refused', exitCode: 1) : Process::result();
    });

    stackLifeProvision($this->child);
    stackLifeProvision($this->child->refresh());

    expect($this->child->fresh()->sandbox_host)->toBe('runner-1')
        ->and($this->child->fresh()->sandbox_container)->toBe("yak-thread-{$this->child->id}")
        ->and($this->child->fresh()->queued_for_slot_at)->not->toBeNull()
        ->and($built)->toBe(0);

    $isDown = false;
    $sandbox->shouldReceive('copyFrom')->once()->andThrow(new RuntimeException('stop here'));
    rescue(fn () => stackLifeProvision($this->child->fresh()), report: false);

    expect($this->child->fresh()->sandbox_host)->toBeNull()
        ->and($built)->toBe(1);
});

it('gives the copy a clone of the data of the parent before it starts, or builds a fresh sandbox', function (bool $isDiskStuck) {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $repository = Repository::query()->where('slug', 'acme/widgets')->sole();
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-widgets', 'mount_path' => '/data/geo']);
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);
    app(DatasetClones::class)->attach($this->parent, $repository, 'yak-thread-parent');
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => $isDiskStuck && str_contains(implode(' ', $process->command), 'device remove') ? Process::result(errorOutput: 'busy', exitCode: 1) : Process::result());

    stackLifeProvision($this->child);

    $operations = stackLifeOperations($this->child, withExec: false);
    $commands = ranProcessCommands();

    if ($isDiskStuck) {
        expect(array_slice($operations, 0, 3))->toBe(['copyFrom', 'destroy', 'create']);
    } else {
        expect($operations)->toBe(['copyFrom', 'start'])
            ->and($commands[0])->toBe("incus config device remove yak-thread-{$this->child->id} data")
            ->and($commands[2])->toContain("tank/yak-data-widgets/v1 tank/yak-clone-thread-{$this->child->id}")
            ->and(DatasetClone::query()->where('owner_id', $this->child->id)->where('owner_type', Thread::class)->exists())->toBeTrue();
    }
})->with(['the disk comes off' => false, 'the disk is stuck' => true]);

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

    stackLifeProvision($this->child);

    expect($sessions->restored)->toBe([$this->child->id])
        ->and($sessions->wake->ready)->toBeFalse()
        ->and($sessions->wake->restoring)->toBeTrue()
        ->and(app(ThreadSandbox::class)->ensureAwake($this->child->fresh())->ready)->toBeTrue();
});
