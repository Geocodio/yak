<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\TaskMode;
use App\Enums\TemplateCopyStatus;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Sandboxes\DeleteTemplateCopyJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\SandboxPoolUsage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;
use Tests\Support\FakeSandboxManager;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    $this->freezeSecond();
    config(['yak.sandbox.servers' => 'runner-1', 'yak.sandbox.base_extras_hash' => '']);
});

/**
 * Records each command. `$answer` may return a result for a command.
 *
 * @param  ?Closure(string): mixed  $answer
 */
function fakeSyncIncus(?Closure $answer = null): ArrayObject
{
    $ran = new ArrayObject;

    Process::fake(function (PendingProcess $process) use ($ran, $answer) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;
        $ran[] = $command;

        return $answer?->__invoke($command) ?? Process::result();
    });

    return $ran;
}

/** @return list<string> */
function remoteCommands(ArrayObject $ran): array
{
    return array_values(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_contains($command, 'runner-')));
}

function syncRepository(array $attributes = []): Repository
{
    return Repository::factory()->create([
        'slug' => 'app',
        'sandbox_snapshot' => 'yak-tpl-app/ready-v2',
        'sandbox_base_version' => (int) config('yak.sandbox.base_version'),
        'sandbox_base_extras_hash' => '',
        'sandbox_built_limited' => false,
        'github_visibility' => 'private',
        ...$attributes,
    ]);
}

function readyRepositoryCopy(Repository $repository, string $server = 'runner-1'): SandboxTemplateCopy
{
    return SandboxTemplateCopy::factory()->ready()->create([
        'server' => $server,
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-app/ready-v2',
        'version' => '2',
        'container' => TemplateCopies::containerName('yak-tpl-app', '2', $repository->id),
    ]);
}

function runSync(): void
{
    test()->artisan('yak:sandbox-servers')->assertSuccessful();
}

function runnerGoesDown(): void
{
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
}

test('the command runs each minute without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'yak:sandbox-servers'));

    expect($event?->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(15);
});

test('with no runners it only stores the disk pool of the main server', function (): void {
    config(['yak.sandbox.servers' => '']);
    Queue::fake();
    $ran = fakeSyncIncus(fn () => Process::result('{"space":{"used":5,"total":10}}'));
    syncRepository();

    runSync();

    expect($ran->getArrayCopy())->toBe(['incus query /1.0/storage-pools/default/resources 2>/dev/null'])
        ->and(app(SandboxPoolUsage::class)->cached())->toBe(['usedBytes' => 5, 'totalBytes' => 10])
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and(SandboxServer::query()->pluck('name')->all())->toBe(['local']);
    Queue::assertNothingPushed();
});

test('a reachable runner gets a row and each copy is queued once', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    syncRepository();

    runSync();
    $this->travel(1)->minutes();
    reachableServer('runner-1');
    runSync();

    expect(SandboxServer::query()->where('name', 'runner-1')->exists())->toBeTrue()
        ->and(SandboxTemplateCopy::query()->count())->toBe(2)
        ->and(SandboxTemplateCopy::query()->whereNull('last_attempt_at')->count())->toBe(0);
    Queue::assertPushed(CopyTemplateToServerJob::class, 2);
});

test('a runner that stops answering is marked with its last answer and cleared when it answers', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    runSync();
    $answeredAt = now()->getTimestamp();

    $this->travel(5)->minutes();
    runnerGoesDown();
    runSync();
    $this->travel(5)->minutes();
    runSync();
    $server = SandboxServer::query()->where('name', 'runner-1')->sole();

    expect($server->unreachable_since?->getTimestamp())->toBe($answeredAt);

    reachableServer('runner-1');
    runSync();

    expect($server->refresh()->unreachable_since)->toBeNull();
});

test('a runner that never answered is marked with the time of the check and gets no command', function (): void {
    Queue::fake();
    $ran = fakeSyncIncus();
    reachableServer('other');
    syncRepository();

    runSync();

    expect(SandboxServer::query()->where('name', 'runner-1')->sole()->unreachable_since?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and(remoteCommands($ran))->toBe([]);
    Queue::assertNothingPushed();
});

test('one failing server does not stop the others', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    fakeSyncIncus(fn (string $command) => str_contains($command, 'incus list runner-1:') ? throw new RuntimeException('broken') : null);
    reachableServer('runner-1');
    reachableServer('runner-2');

    runSync();

    expect(SandboxTemplateCopy::query()->where('server', 'runner-2')->count())->toBe(1);
});

test('a removed server that gives no answer keeps its rows and gets no new ones', function (): void {
    config(['yak.sandbox.servers' => '']);
    Queue::fake();
    fakeSyncIncus();
    reachableServer('other');
    SandboxServer::factory()->create(['name' => 'runner-1']);
    $copy = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    syncRepository();

    runSync();

    expect(SandboxTemplateCopy::query()->sole()->id)->toBe($copy->id);
    Queue::assertNothingPushed();
});

test('a delete is queued once while the first one waits', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    runSync();
    runSync();

    Queue::assertPushed(DeleteTemplateCopyJob::class, 1);
});

test('at most three copies wait at once, the base image first and then the last used repositories', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');

    foreach (['old' => 30, 'never' => null, 'new' => 1, 'middle' => 10] as $slug => $daysAgo) {
        syncRepository(['slug' => $slug, 'sandbox_snapshot' => "yak-tpl-{$slug}/ready-v2"]);

        // The task also gets a thread of the same moment.
        if ($daysAgo !== null) {
            $this->travelTo(now()->subDays($daysAgo), fn () => YakTask::factory()->create(['repo' => $slug]));
        }
    }

    $queued = fn (): array => SandboxTemplateCopy::query()->whereNotNull('last_attempt_at')->pluck('source')->sort()->values()->all();

    runSync();
    runSync();

    expect($queued())->toBe(['yak-base/ready', 'yak-tpl-middle/ready-v2', 'yak-tpl-new/ready-v2']);
    Queue::assertPushed(CopyTemplateToServerJob::class, 3);

    SandboxTemplateCopy::query()->whereNotNull('last_attempt_at')->update(['status' => TemplateCopyStatus::Ready]);
    runSync();

    expect($queued())->toHaveCount(5);
    Queue::assertPushed(CopyTemplateToServerJob::class, 5);
});

test('a retry of a failed copy counts as one that waits', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    $copy = readyRepositoryCopy(syncRepository());
    $copy->update(['status' => TemplateCopyStatus::Failed, 'last_attempt_at' => now()->subHours(2)]);

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and(app(TemplateCopies::class)->queuedCount())->toBe(2);
});

test('a revoked copy is deleted after its runner comes back', function (): void {
    $ran = fakeSyncIncus();
    $repository = syncRepository();
    $copy = readyRepositoryCopy($repository);
    SandboxServer::factory()->create(['name' => 'runner-1']);
    reachableServer('runner-1');
    runnerGoesDown();

    $repository->update(['github_visibility' => 'public']);
    app(IncusSandboxManager::class)->invalidateTemplate($repository);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(remoteCommands($ran))->toBe([]);

    reachableServer('runner-1');
    runSync();

    expect(remoteCommands($ran))->toContain("incus delete runner-1:{$copy->container} --force")
        ->and(SandboxTemplateCopy::query()->find($copy->id))->toBeNull();
});

test('destroying a template revokes the copies first and queues their deletes', function (): void {
    Queue::fake();
    $repository = syncRepository();
    $copy = readyRepositoryCopy($repository);
    reachableServer('runner-1');
    $statusAtDelete = null;
    fakeSyncIncus(function () use ($copy, &$statusAtDelete): void {
        $statusAtDelete = $copy->fresh()->status;
    });

    app(IncusSandboxManager::class)->destroyTemplate($repository);

    expect($statusAtDelete)->toBe(TemplateCopyStatus::Deleting);
    Queue::assertPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $copy->id);
});

test('a deleted repository has its copies revoked at once', function (): void {
    $repository = syncRepository();
    $copy = readyRepositoryCopy($repository);

    $repository->delete();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('queueing copies everywhere skips a runner that gives no answer', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    reachableServer('runner-2');

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect(SandboxTemplateCopy::query()->pluck('server')->all())->toBe(['runner-2']);
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

test('each hour a container without a row is deleted, and nothing else', function (): void {
    $repository = syncRepository();
    $cut = TemplateCopies::containerName('yak-tpl-' . str_repeat('long-', 15), '3', 7);
    $leftovers = [$cut, 'yak-tpl-gone-r99-v1', 'yak-base-v3', 'yak-base-v3-0123456789ab'];
    $others = [
        'yak-base', 'yak-base-v3-copy', 'yak-tpl-app', 'yak-tpl-app-v2', 'yak-thread-4', 'task-9', 'deploy-2',
        'my-yak-base-v3', 'yak-tpl-app-r1-v2-old', 'yak-tpl-app-r1-v2;reboot', 'yak-tpl-' . str_repeat('a', 60) . '-r1-v1',
    ];
    $ran = fakeSyncIncus(fn (string $command) => str_starts_with($command, 'incus list ') ? Process::result(implode("\n", [...$leftovers, ...$others]) . "\n") : null);
    Queue::fake();
    reachableServer('runner-1');

    runSync();
    runSync();

    $rows = SandboxTemplateCopy::query()->where('status', TemplateCopyStatus::Deleting)->pluck('container')->all();

    expect(strlen($cut))->toBe(63)
        ->and($rows)->toEqualCanonicalizing($leftovers)
        ->and(array_values(array_filter(remoteCommands($ran), fn (string $command): bool => str_starts_with($command, 'incus list'))))
        ->toBe(['incus list runner-1: --format csv --columns n']);
    Queue::assertPushed(DeleteTemplateCopyJob::class, count($leftovers));
});

test('a listed container that has a row is left alone', function (): void {
    $repository = syncRepository();
    $copy = readyRepositoryCopy($repository);
    fakeSyncIncus(fn (string $command) => str_starts_with($command, 'incus list ') ? Process::result("{$copy->container}\n") : null);
    Queue::fake();
    reachableServer('runner-1');

    runSync();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);
});

test('a finished setup queues the copies of the new template', function (): void {
    Queue::fake([CopyTemplateToServerJob::class]);
    Process::fake(['*' => Process::result('')]);
    reachableServer('runner-1');
    $agent = (new FakeAgentRunner)->queueResult(new AgentRunResult(sessionId: 'sess', resultSummary: 'Done', costUsd: 0.0, numTurns: 1, durationMs: 1, isError: false, rawOutput: '{}'));
    app()->instance(AgentRunner::class, $agent);
    // The fake stamps nothing on the repository; the real promotion saves the base version.
    app()->instance(IncusSandboxManager::class, new class extends FakeSandboxManager
    {
        public function promoteToTemplate(string $containerName, Repository $repository): string
        {
            $repository->update(['sandbox_base_version' => (int) config('yak.sandbox.base_version'), 'sandbox_base_extras_hash' => '']);

            return 'yak-tpl-fresh/ready-v1';
        }
    });
    Repository::factory()->create(['slug' => 'fresh', 'setup_status' => 'pending', 'github_visibility' => 'public']);

    (new SetupYakJob(YakTask::factory()->pending()->create(['repo' => 'fresh', 'mode' => TaskMode::Setup])))->handle($agent);

    // A public repository is only up to date once the job saved how the template was built.
    expect(SandboxTemplateCopy::query()->whereNotNull('repository_id')->whereNotNull('last_attempt_at')->count())->toBe(1);
    Queue::assertPushed(CopyTemplateToServerJob::class);
});
