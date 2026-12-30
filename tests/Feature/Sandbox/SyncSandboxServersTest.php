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
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\HealthCheck\Registry;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\SandboxPoolUsage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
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

function runSandboxServersSync(): void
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

    runSandboxServersSync();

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

    runSandboxServersSync();
    $this->travel(1)->minutes();
    reachableServer('runner-1');
    runSandboxServersSync();

    expect(SandboxServer::query()->where('name', 'runner-1')->exists())->toBeTrue()
        ->and(SandboxTemplateCopy::query()->count())->toBe(2)
        ->and(SandboxTemplateCopy::query()->whereNull('last_attempt_at')->count())->toBe(0);
    Queue::assertPushed(CopyTemplateToServerJob::class, 2);
});

test('a runner that stops answering is marked with its last answer and cleared when it answers', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    runSandboxServersSync();
    $answeredAt = now()->getTimestamp();

    $this->travel(5)->minutes();
    runnerGoesDown();
    runSandboxServersSync();
    $this->travel(5)->minutes();
    runSandboxServersSync();
    $server = SandboxServer::query()->where('name', 'runner-1')->sole();

    expect($server->unreachable_since?->getTimestamp())->toBe($answeredAt)
        ->and(app(SandboxServers::class)->silentSince('runner-1'))->not->toBeNull();

    reachableServer('runner-1');
    runSandboxServersSync();

    // The next silence counts from its own start.
    expect($server->refresh()->unreachable_since)->toBeNull()
        ->and(app(SandboxServers::class)->silentSince('runner-1'))->toBeNull();
});

test('a runner that never answered is marked with the time of the check and gets no command', function (): void {
    Queue::fake();
    $ran = fakeSyncIncus();
    reachableServer('other');
    syncRepository();

    runSandboxServersSync();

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

    runSandboxServersSync();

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

    runSandboxServersSync();

    expect(SandboxTemplateCopy::query()->sole()->id)->toBe($copy->id);
    Queue::assertNothingPushed();
});

test('a delete is queued once while the first one waits', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    runSandboxServersSync();
    runSandboxServersSync();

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

    runSandboxServersSync();
    runSandboxServersSync();

    expect($queued())->toBe(['yak-base/ready', 'yak-tpl-middle/ready-v2', 'yak-tpl-new/ready-v2']);
    Queue::assertPushed(CopyTemplateToServerJob::class, 3);

    SandboxTemplateCopy::query()->whereNotNull('last_attempt_at')->update(['status' => TemplateCopyStatus::Ready]);
    runSandboxServersSync();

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
    runSandboxServersSync();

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

    runSandboxServersSync();
    runSandboxServersSync();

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
    $copy->update(['ready_at' => now()->subHour()]);
    fakeSyncIncus(fn (string $command) => str_starts_with($command, 'incus list ') ? Process::result("{$copy->container}\n") : null);
    Queue::fake();
    reachableServer('runner-1');

    runSandboxServersSync();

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

/** @return list<string> */
function hostileNames(int $count, int $from = 1): array
{
    return array_map(fn (int $number): string => "yak-tpl-gone-r{$number}-v1", range($from, $from + $count - 1));
}

function fakeListing(array &$names, int $exitCode = 0): ArrayObject
{
    return fakeSyncIncus(function (string $command) use (&$names, $exitCode) {
        return str_starts_with($command, 'incus list ') ? Process::result(implode("\n", $names) . "\n", exitCode: $exitCode) : null;
    });
}

test('a leftover behind many known copies is still found', function (): void {
    Queue::fake();
    $known = SandboxTemplateCopy::factory()->ready()->count(120)
        ->sequence(fn (Sequence $sequence): array => ['container' => "yak-tpl-known-r{$sequence->index}-v1"])
        ->create()->pluck('container')->all();
    $names = [...$known, 'yak-tpl-gone-r99-v1'];
    fakeListing($names);
    reachableServer('runner-1');

    runSandboxServersSync();

    expect(SandboxTemplateCopy::query()->where('container', 'yak-tpl-gone-r99-v1')->value('status'))->toBe(TemplateCopyStatus::Deleting);
});

test('a runner that lists new names each hour never has more than 100 leftovers', function (): void {
    Queue::fake();
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'unknown template copies'));
    $names = hostileNames(150);
    fakeListing($names);
    reachableServer('runner-1');
    runSandboxServersSync();

    $this->travel(61)->minutes();
    $names = hostileNames(150, 1000);
    reachableServer('runner-1');
    runSandboxServersSync();

    expect(SandboxTemplateCopy::query()->where('source', '')->count())->toBe(100);
});

test('a listing over the size limit makes no rows and leaves the other server alone', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    Exceptions::fake();
    $huge = 'yak-tpl-gone-r1-v1' . PHP_EOL . str_repeat('x', 1024 * 1024);
    fakeSyncIncus(fn (string $command) => match (true) {
        str_starts_with($command, 'incus list runner-1:') => Process::result($huge),
        str_starts_with($command, 'incus list runner-2:') => Process::result('yak-tpl-gone-r2-v1'),
        default => null,
    });
    reachableServer('runner-1');
    reachableServer('runner-2');

    runSandboxServersSync();

    expect(SandboxTemplateCopy::query()->where('source', '')->pluck('server')->all())->toBe(['runner-2']);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => str_contains($failure->getMessage(), 'runner-1 gave more than'));
});

test('a failed listing makes no rows and is tried again after five minutes', function (): void {
    Queue::fake();
    Exceptions::fake();
    $names = ['yak-tpl-gone-r1-v1'];
    $ran = fakeListing($names, exitCode: 1);
    $listings = fn (): int => count(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_starts_with($command, 'incus list ')));
    reachableServer('runner-1');

    runSandboxServersSync();
    runSandboxServersSync();

    expect($listings())->toBe(1)
        ->and(SandboxTemplateCopy::query()->where('source', '')->count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => str_contains($failure->getMessage(), 'exit 1'));

    $this->travel(6)->minutes();
    reachableServer('runner-1');
    runSandboxServersSync();

    expect($listings())->toBe(2);
});

test('at most 20 deletes are offered per server, real templates before leftovers', function (): void {
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    $leftovers = SandboxTemplateCopy::factory()->count(20)->create(['status' => TemplateCopyStatus::Deleting, 'source' => '']);
    $real = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    runSandboxServersSync();

    Queue::assertPushed(DeleteTemplateCopyJob::class, 20);
    Queue::assertPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $real->id);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $leftovers->last()->id);
});

test('a failed delete waits five minutes and does not hold up the other deletes', function (): void {
    reachableServer('runner-1');
    $broken = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    $fine = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    $ran = fakeSyncIncus(fn (string $command) => str_contains($command, "delete runner-1:{$broken->container} ") ? Process::result(errorOutput: 'busy', exitCode: 1) : null);
    $attempts = fn (): int => count(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_contains($command, "delete runner-1:{$broken->container} ")));

    runSandboxServersSync();

    expect($attempts())->toBe(1)
        ->and($fine->fresh())->toBeNull();

    runSandboxServersSync();

    expect($attempts())->toBe(1);

    $this->travel(6)->minutes();
    reachableServer('runner-1');
    runSandboxServersSync();

    expect($attempts())->toBe(2);
});

test('a copy for a server that stopped answering holds no slot', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    reachableServer('runner-2');
    SandboxTemplateCopy::factory()->count(3)->create(['server' => 'runner-1', 'last_attempt_at' => now()]);

    app(TemplateCopyQueue::class)->copiesEverywhere();

    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

test('copies stay revoked when the local delete throws, and the next run queues their delete', function (): void {
    Queue::fake();
    $repository = syncRepository();
    $copy = readyRepositoryCopy($repository);
    reachableServer('runner-1');
    fakeSyncIncus(fn (string $command) => str_contains($command, 'delete yak-tpl-app ') ? throw new RuntimeException('no incus') : null);

    expect(fn () => app(IncusSandboxManager::class)->destroyTemplate($repository))->toThrow(RuntimeException::class)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);

    runSandboxServersSync();

    Queue::assertPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $copy->id);
});

function removedRunner(): void
{
    Queue::fake();
    fakeSyncIncus();
    reachableServer('runner-1');
    runSandboxServersSync();
    config(['yak.sandbox.servers' => '']);
    runnerGoesDown();
    // The names are kept for the lifetime of a reading.
    test()->travel(1)->minutes();
    runSandboxServersSync();
    test()->travel(1)->minutes();
}

test('a removed runner that gives no answer leaves the list, the health check and the page', function (): void {
    removedRunner();

    expect(app(SandboxServers::class)->names())->toBe(['local'])
        ->and(SandboxServer::query()->pluck('name')->all())->toBe(['local'])
        ->and(app(Registry::class)->ids())->not->toContain('sandbox-servers')
        ->and(SandboxTemplateCopy::query()->where('server', 'runner-1')->count())->toBe(1);
    $this->actingAs(User::factory()->create())->get(route('servers.index'))
        ->assertInertia(fn (Assert $page) => $page->has('servers', 1));
});

test('a removed runner with a thread on it keeps its row', function (): void {
    Thread::factory()->create(['sandbox_host' => 'runner-1']);

    removedRunner();

    expect(app(SandboxServers::class)->names())->toBe(['local', 'runner-1'])
        ->and(SandboxServer::query()->where('name', 'runner-1')->exists())->toBeTrue();
});

test('a ready copy that its server does not list is copied again', function (): void {
    Queue::fake();
    $copy = readyRepositoryCopy(syncRepository());
    $copy->update(['ready_at' => now()->subMinute(), 'last_attempt_at' => now()->subMinute()]);
    $version = (string) config('yak.sandbox.base_version');
    $justReady = SandboxTemplateCopy::factory()->ready()->create([
        'source' => 'yak-base/ready',
        'version' => $version,
        'container' => TemplateCopies::containerName('yak-base', $version),
    ]);
    $names = [];
    fakeListing($names);
    reachableServer('runner-1');

    runSandboxServersSync();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($copy->ready_at)->toBeNull()
        ->and($copy->last_attempt_at)->toBeNull()
        // Ready since the listing started, so it may be missing from it.
        ->and($justReady->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a failed listing leaves ready copies ready', function (): void {
    Queue::fake();
    Exceptions::fake();
    $copy = readyRepositoryCopy(syncRepository());
    $copy->update(['ready_at' => now()->subMinute()]);
    $names = [];
    fakeListing($names, exitCode: 1);
    reachableServer('runner-1');

    runSandboxServersSync();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a listing that reaches its time limit pauses the server, and it is scanned again after the pause', function (): void {
    Queue::fake();
    Exceptions::fake();
    $listings = 0;
    fakeSyncIncus(function (string $command) use (&$listings): void {
        if (str_starts_with($command, 'incus list ') && ++$listings === 1) {
            $process = new SymfonyProcess(['incus']);
            $process->setTimeout(30);

            throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
        }
    });
    reachableServer('runner-1');

    runSandboxServersSync();

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeTrue()
        ->and($listings)->toBe(1);

    // Added again during the pause, which asks for a scan at once.
    Cache::forget('sandbox-server-scan:runner-1');
    runSandboxServersSync();
    expect($listings)->toBe(1);

    $this->travel(6)->minutes();
    reachableServer('runner-1');
    runSandboxServersSync();

    expect($listings)->toBe(2);
});

test('a server that is back or added again is scanned at once', function (bool $isRemoved): void {
    Queue::fake();
    $ran = fakeSyncIncus();
    $listings = fn (): int => count(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_starts_with($command, 'incus list ')));
    reachableServer('runner-1');
    runSandboxServersSync();

    config(['yak.sandbox.servers' => $isRemoved ? '' : 'runner-1']);
    runnerGoesDown();
    $this->travel(1)->minutes();
    runSandboxServersSync();
    config(['yak.sandbox.servers' => 'runner-1']);
    $this->travel(1)->minutes();
    reachableServer('runner-1');
    runSandboxServersSync();

    expect($listings())->toBe(2);
})->with(['back' => false, 'added again' => true]);

test('the templates are loaded once for all runners', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    reachableServer('runner-1');
    reachableServer('runner-2');
    syncRepository();
    app(TemplateCopyQueue::class)->copiesEverywhere();
    DB::enableQueryLog();

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/["`]sandbox_snapshot["`] is not null/', $query['query']) === 1))->toHaveCount(1);
});

test('copies whose jobs are lost give their slots back', function (int $minutesAgo, int $queued): void {
    Queue::fake();
    reachableServer('runner-1');
    $lost = SandboxTemplateCopy::factory()->count(3)->create(['server' => 'runner-1', 'last_attempt_at' => now()->subMinutes($minutesAgo)]);

    expect(app(TemplateCopies::class)->queuedCount())->toBe($queued)
        ->and($lost)->toHaveCount(3);
})->with(['waiting' => [19, 3], 'lost' => [21, 0]]);
