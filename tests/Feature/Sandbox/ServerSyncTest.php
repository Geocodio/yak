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
use App\Models\ThreadRepository;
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
    config(['yak.sandbox.servers' => 'runner-1', 'yak.sandbox.base_extras_hash' => '']);
});

/**
 * Records each command. `$answer` may return a result for a command.
 *
 * @param  ?Closure(string): mixed  $answer
 */
function syncIncus(?Closure $answer = null): ArrayObject
{
    $ran = new ArrayObject;

    Process::fake(function (PendingProcess $process) use ($ran, $answer) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;
        $ran[] = $command;

        return $answer?->__invoke($command) ?? Process::result();
    });

    return $ran;
}

/** Every runner lists these names. The list is read at the time of each listing. */
function listingIncus(array &$names, int $exitCode = 0): ArrayObject
{
    return syncIncus(function (string $command) use (&$names, $exitCode) {
        return str_starts_with($command, 'incus list ') ? Process::result(implode("\n", $names) . "\n", exitCode: $exitCode) : null;
    });
}

/** @return list<string> */
function commandsStarting(ArrayObject $ran, string $prefix): array
{
    return array_values(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_starts_with($command, $prefix)));
}

/** @return list<string> */
function commandsOnRunners(ArrayObject $ran): array
{
    return array_values(array_filter($ran->getArrayCopy(), fn (string $command): bool => str_contains($command, 'runner-')));
}

function currentRepository(array $attributes = []): Repository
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

function readyCopyOf(Repository $repository): SandboxTemplateCopy
{
    return SandboxTemplateCopy::factory()->ready()->create([
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-app/ready-v2',
        'version' => '2',
        'container' => TemplateCopies::containerName('yak-tpl-app', '2', $repository->id),
    ]);
}

function syncServers(): void
{
    test()->artisan('yak:sandbox-servers')->assertSuccessful();
}

function runnerFallsSilent(): void
{
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
}

/** Lets time pass, after which the runner still answers. */
function passMinutes(int $minutes): void
{
    test()->travel($minutes)->minutes();
    reachableServer('runner-1');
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
    $ran = syncIncus(fn () => Process::result('{"space":{"used":5,"total":10}}'));
    currentRepository();

    syncServers();

    expect($ran->getArrayCopy())->toBe(['incus query /1.0/storage-pools/default/resources 2>/dev/null'])
        ->and(app(SandboxPoolUsage::class)->cached())->toBe(['usedBytes' => 5, 'totalBytes' => 10])
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and(SandboxServer::query()->pluck('name')->all())->toBe(['local']);
    Queue::assertNothingPushed();
});

test('a runner that answers gets a row and each of its copies is queued once', function (): void {
    Queue::fake();
    syncIncus();
    reachableServer('runner-1');
    currentRepository();

    syncServers();
    passMinutes(1);
    syncServers();

    expect(SandboxServer::query()->where('name', 'runner-1')->exists())->toBeTrue()
        ->and(SandboxTemplateCopy::query()->count())->toBe(2)
        ->and(SandboxTemplateCopy::query()->whereNull('last_attempt_at')->count())->toBe(0);
    Queue::assertPushed(CopyTemplateToServerJob::class, 2);
});

test('a runner that stops answering is marked with its last answer until it answers again', function (): void {
    Queue::fake();
    syncIncus();
    reachableServer('runner-1');
    syncServers();
    $answeredAt = now()->getTimestamp();

    $this->travel(5)->minutes();
    runnerFallsSilent();
    syncServers();
    $this->travel(5)->minutes();
    syncServers();
    $server = SandboxServer::query()->where('name', 'runner-1')->sole();

    expect($server->unreachable_since?->getTimestamp())->toBe($answeredAt)
        ->and(app(SandboxServers::class)->silentSince('runner-1'))->not->toBeNull();

    reachableServer('runner-1');
    syncServers();

    // The next silence counts from its own start.
    expect($server->refresh()->unreachable_since)->toBeNull()
        ->and(app(SandboxServers::class)->silentSince('runner-1'))->toBeNull();
});

test('a runner that never answered is marked with the time of the check and gets no command', function (): void {
    Queue::fake();
    $ran = syncIncus();
    reachableServer('other');
    currentRepository();

    syncServers();

    expect(SandboxServer::query()->where('name', 'runner-1')->sole()->unreachable_since?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and(commandsOnRunners($ran))->toBe([]);
    Queue::assertNothingPushed();
});

test('one failing server does not stop the others', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    Exceptions::fake();
    syncIncus(fn (string $command) => str_contains($command, 'incus list runner-1:') ? throw new RuntimeException('broken') : null);
    reachableServer('runner-1');
    reachableServer('runner-2');

    syncServers();

    expect(SandboxTemplateCopy::query()->where('server', 'runner-2')->count())->toBe(1);
});

test('a removed runner that gives no answer leaves the list, the health check and the page, and keeps its copy rows', function (): void {
    Queue::fake();
    $ran = syncIncus();
    reachableServer('runner-1');
    syncServers();
    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Deleting]);
    config(['yak.sandbox.servers' => '']);
    runnerFallsSilent();
    // The names are kept for the lifetime of a reading.
    $this->travel(1)->minutes();
    $before = count($ran);
    syncServers();
    $this->travel(1)->minutes();

    expect(app(SandboxServers::class)->names())->toBe(['local'])
        ->and(SandboxServer::query()->pluck('name')->all())->toBe(['local'])
        ->and(app(Registry::class)->ids())->not->toContain('sandbox-servers')
        ->and(SandboxTemplateCopy::query()->where('server', 'runner-1')->count())->toBe(1)
        ->and(commandsOnRunners(new ArrayObject(array_slice($ran->getArrayCopy(), $before))))->toBe([]);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);
    $this->actingAs(User::factory()->create())->get(route('servers.index'))
        ->assertInertia(fn (Assert $page) => $page->has('servers', 1));
});

test('a removed runner with a thread on it keeps its row', function (): void {
    config(['yak.sandbox.servers' => '']);
    Queue::fake();
    syncIncus();
    reachableServer('other');
    SandboxServer::factory()->create(['name' => 'runner-1']);
    Thread::factory()->create(['sandbox_host' => 'runner-1']);

    syncServers();

    expect(SandboxServer::query()->where('name', 'runner-1')->exists())->toBeTrue()
        ->and(app(SandboxServers::class)->names())->toBe(['local', 'runner-1']);
});

test('at most three copies wait at once, the base image first and then the last used repositories', function (): void {
    Queue::fake();
    syncIncus();

    $now = now();

    foreach (['old' => 15, 'never' => null, 'new' => 1, 'threaded' => 20] as $slug => $daysAgo) {
        currentRepository(['slug' => $slug, 'sandbox_snapshot' => "yak-tpl-{$slug}/ready-v2"]);

        if ($daysAgo !== null) {
            $this->travelTo($now->copy()->subDays($daysAgo), fn () => YakTask::factory()->create(['repo' => $slug]));
        }
    }

    // A thread that uses the repository counts as much as a task.
    $this->travelTo($now->copy()->subDays(10), fn () => ThreadRepository::factory()->create(['repo' => 'threaded']));
    // Travelling with a callback ends the frozen clock.
    $this->travelTo($now);
    reachableServer('runner-1');

    $queued = fn (): array => SandboxTemplateCopy::query()->whereNotNull('last_attempt_at')->pluck('source')->sort()->values()->all();

    syncServers();
    syncServers();

    expect($queued())->toBe(['yak-base/ready', 'yak-tpl-new/ready-v2', 'yak-tpl-threaded/ready-v2']);
    Queue::assertPushed(CopyTemplateToServerJob::class, 3);

    SandboxTemplateCopy::query()->whereNotNull('last_attempt_at')->update(['status' => TemplateCopyStatus::Ready]);
    syncServers();

    expect($queued())->toHaveCount(5);
    Queue::assertPushed(CopyTemplateToServerJob::class, 5);
});

test('a retry of a failed copy counts as one that waits', function (): void {
    Queue::fake();
    reachableServer('runner-1');
    $copy = readyCopyOf(currentRepository());
    $copy->update(['status' => TemplateCopyStatus::Failed, 'last_attempt_at' => now()->subHours(2)]);

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and(app(TemplateCopies::class)->queuedCount())->toBe(2);
});

test('a waiting copy holds its slot for 20 minutes', function (): void {
    SandboxTemplateCopy::factory()->count(3)->create(['last_attempt_at' => now()]);
    $this->travel(19)->minutes();

    expect(app(TemplateCopies::class)->queuedCount())->toBe(3);

    $this->travel(2)->minutes();

    expect(app(TemplateCopies::class)->queuedCount())->toBe(0);
});

test('copies go only to runners that answer, and a silent one holds no slot', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    reachableServer('runner-2');
    SandboxTemplateCopy::factory()->count(3)->create(['server' => 'runner-1', 'last_attempt_at' => now()]);

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect(SandboxTemplateCopy::query()->where('server', 'runner-2')->count())->toBe(1)
        ->and(SandboxTemplateCopy::query()->where('server', 'runner-1')->count())->toBe(3);
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

test('a paused server gets neither copies nor deletes', function (): void {
    Queue::fake();
    reachableServer('runner-1');
    SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    app(SandboxServers::class)->pause('runner-1');

    app(TemplateCopyQueue::class)->copiesEverywhere();
    app(TemplateCopyQueue::class)->deletesEverywhere();

    Queue::assertNothingPushed();
    expect(SandboxTemplateCopy::query()->count())->toBe(1);
});

test('the templates are loaded once for all runners', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    reachableServer('runner-1');
    reachableServer('runner-2');
    currentRepository();
    app(TemplateCopyQueue::class)->copiesEverywhere();
    DB::enableQueryLog();

    app(TemplateCopyQueue::class)->copiesEverywhere();

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/["`]sandbox_snapshot["`] is not null/', $query['query']) === 1))->toHaveCount(1);
});

test('at most 20 deletes are offered per server, real templates before leftovers, each once', function (): void {
    Queue::fake();
    reachableServer('runner-1');
    $leftovers = SandboxTemplateCopy::factory()->count(20)->create(['status' => TemplateCopyStatus::Deleting, 'source' => '']);
    $real = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    app(TemplateCopyQueue::class)->deletesEverywhere();
    app(TemplateCopyQueue::class)->deletesEverywhere();

    Queue::assertPushed(DeleteTemplateCopyJob::class, 20);
    Queue::assertPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $real->id);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $leftovers->last()->id);
});

test('a failed delete waits five minutes and does not hold up the other deletes', function (): void {
    reachableServer('runner-1');
    $broken = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    $fine = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    $ran = syncIncus(fn (string $command) => str_contains($command, "delete runner-1:{$broken->container} ") ? Process::result(errorOutput: 'busy', exitCode: 1) : null);
    $attempts = fn (): int => count(commandsStarting($ran, "incus delete runner-1:{$broken->container} "));

    syncServers();
    expect($attempts())->toBe(1)
        ->and($fine->fresh())->toBeNull();

    syncServers();
    expect($attempts())->toBe(1);

    passMinutes(6);
    syncServers();
    expect($attempts())->toBe(2);
});

test('a delete that was too slow waits an hour, so it does not pause its server over and over', function (): void {
    Queue::fake();
    Process::fake(function (): void {
        $process = new SymfonyProcess(['incus']);
        $process->setTimeout(60);

        throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
    });
    reachableServer('runner-1');
    $copy = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);
    $job = new DeleteTemplateCopyJob($copy->id);

    try {
        app()->call([$job, 'handle']);
    } catch (ProcessTimedOutException $exception) {
        $job->failed($exception);
    }

    passMinutes(6);
    app(TemplateCopyQueue::class)->deletesEverywhere();

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);

    passMinutes(55);
    app(TemplateCopyQueue::class)->deletesEverywhere();

    Queue::assertPushed(DeleteTemplateCopyJob::class, 1);
});

test('a revoked copy is deleted after its runner comes back', function (): void {
    $ran = syncIncus();
    $repository = currentRepository();
    $copy = readyCopyOf($repository);
    SandboxServer::factory()->create(['name' => 'runner-1']);
    reachableServer('runner-1');
    runnerFallsSilent();

    $repository->update(['github_visibility' => 'public']);
    app(IncusSandboxManager::class)->invalidateTemplate($repository);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(commandsOnRunners($ran))->toBe([]);

    reachableServer('runner-1');
    syncServers();

    expect(commandsOnRunners($ran))->toContain("incus delete runner-1:{$copy->container} --force")
        ->and($copy->fresh())->toBeNull();
});

test('destroying a template revokes the copies first, so they stay revoked when the local delete throws', function (bool $isThrowing): void {
    Queue::fake();
    $repository = currentRepository();
    $copy = readyCopyOf($repository);
    reachableServer('runner-1');
    $statusAtDelete = null;
    syncIncus(function (string $command) use ($copy, $isThrowing, &$statusAtDelete): void {
        $statusAtDelete ??= $copy->fresh()->status;

        if ($isThrowing && str_contains($command, 'delete yak-tpl-app ')) {
            throw new RuntimeException('no incus');
        }
    });

    rescue(fn () => app(IncusSandboxManager::class)->destroyTemplate($repository), report: false);

    expect($statusAtDelete)->toBe(TemplateCopyStatus::Deleting)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);

    if ($isThrowing) {
        Queue::assertNotPushed(DeleteTemplateCopyJob::class);
        app(TemplateCopyQueue::class)->deletesEverywhere();
    }

    Queue::assertPushed(DeleteTemplateCopyJob::class, fn (DeleteTemplateCopyJob $job): bool => $job->copyId === $copy->id);
})->with(['the delete works' => false, 'the delete throws' => true]);

test('each hour a listed copy without a row gets one to delete it by, and nothing else does', function (): void {
    $known = SandboxTemplateCopy::factory()->ready()->count(120)
        ->sequence(fn (Sequence $sequence): array => ['container' => "yak-tpl-known-r{$sequence->index}-v1"])
        ->create(['ready_at' => now()->subHour()])->pluck('container')->all();
    $names = [...$known, 'yak-tpl-gone-r99-v1', 'yak-base-v3', 'yak-base', 'yak-thread-4'];
    $ran = listingIncus($names);
    Queue::fake();
    reachableServer('runner-1');

    syncServers();
    passMinutes(59);
    syncServers();

    expect(SandboxTemplateCopy::query()->where('source', '')->orderBy('container')->get(['container', 'version', 'status'])->toArray())->toBe([
        ['container' => 'yak-base-v3', 'version' => '3', 'status' => 'deleting'],
        ['container' => 'yak-tpl-gone-r99-v1', 'version' => '1', 'status' => 'deleting'],
    ])
        ->and(commandsStarting($ran, 'incus list'))->toBe(['incus list runner-1: --format csv --columns n']);

    passMinutes(2);
    syncServers();

    expect(commandsStarting($ran, 'incus list'))->toHaveCount(2);
});

test('a runner that lists new names each hour never has more than 100 leftovers', function (): void {
    Queue::fake();
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'unknown template copies'));
    $hostile = fn (int $from): array => array_map(fn (int $number): string => "yak-tpl-gone-r{$number}-v1", range($from, $from + 149));
    $names = $hostile(1);
    listingIncus($names);
    reachableServer('runner-1');
    syncServers();

    passMinutes(61);
    $names = $hostile(1000);
    syncServers();

    expect(SandboxTemplateCopy::query()->where('source', '')->count())->toBe(100);
});

test('a listing over the size limit makes no rows and leaves the other server alone', function (): void {
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    Queue::fake();
    Exceptions::fake();
    $huge = 'yak-tpl-gone-r1-v1' . PHP_EOL . str_repeat('x', 1024 * 1024);
    syncIncus(fn (string $command) => match (true) {
        str_starts_with($command, 'incus list runner-1:') => Process::result($huge),
        str_starts_with($command, 'incus list runner-2:') => Process::result('yak-tpl-gone-r2-v1'),
        default => null,
    });
    reachableServer('runner-1');
    reachableServer('runner-2');

    syncServers();

    expect(SandboxTemplateCopy::query()->where('source', '')->pluck('server')->all())->toBe(['runner-2']);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => str_contains($failure->getMessage(), 'runner-1 gave more than 1048576 bytes'));
});

test('a failed listing changes no row and is tried again after five minutes', function (): void {
    Queue::fake();
    Exceptions::fake();
    $copy = readyCopyOf(currentRepository());
    $copy->update(['ready_at' => now()->subMinute()]);
    $names = ['yak-tpl-gone-r1-v1'];
    $ran = listingIncus($names, exitCode: 1);
    reachableServer('runner-1');

    syncServers();
    passMinutes(4);
    syncServers();

    expect(commandsStarting($ran, 'incus list'))->toHaveCount(1)
        ->and(SandboxTemplateCopy::query()->where('source', '')->count())->toBe(0)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => str_contains($failure->getMessage(), 'exit 1'));

    passMinutes(2);
    syncServers();

    expect(commandsStarting($ran, 'incus list'))->toHaveCount(2);
});

test('a ready copy that its server lists stays ready', function (): void {
    Queue::fake();
    $copy = readyCopyOf(currentRepository());
    $copy->update(['ready_at' => now()->subHour()]);
    $names = [$copy->container];
    listingIncus($names);
    reachableServer('runner-1');

    syncServers();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);
});

test('a ready copy that its server does not list is copied again', function (): void {
    Queue::fake();
    $copy = readyCopyOf(currentRepository());
    $copy->update(['ready_at' => now()->subMinute(), 'last_attempt_at' => now()->subMinute()]);
    $version = (string) config('yak.sandbox.base_version');
    $justReady = SandboxTemplateCopy::factory()->ready()->create([
        'source' => 'yak-base/ready',
        'version' => $version,
        'container' => TemplateCopies::containerName('yak-base', $version),
    ]);
    $names = [];
    listingIncus($names);
    reachableServer('runner-1');

    syncServers();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($copy->ready_at)->toBeNull()
        ->and($copy->last_attempt_at)->toBeNull()
        // Ready since the listing started, so it may be missing from it.
        ->and($justReady->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a listing that reaches its time limit pauses the server, and it is scanned again after the pause', function (): void {
    Queue::fake();
    Exceptions::fake();
    $listings = 0;
    syncIncus(function (string $command) use (&$listings): void {
        if (str_starts_with($command, 'incus list ') && ++$listings === 1) {
            $process = new SymfonyProcess(['incus']);
            $process->setTimeout(30);

            throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
        }
    });
    reachableServer('runner-1');

    syncServers();

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeTrue()
        ->and($listings)->toBe(1);

    // Added again during the pause, which asks for a scan at once.
    Cache::forget('sandbox-server-scan:runner-1');
    syncServers();
    expect($listings)->toBe(1);

    passMinutes(6);
    syncServers();

    expect($listings)->toBe(2);
});

test('a server that is back or added again is scanned at once', function (bool $isRemoved): void {
    Queue::fake();
    $ran = syncIncus();
    reachableServer('runner-1');
    syncServers();

    config(['yak.sandbox.servers' => $isRemoved ? '' : 'runner-1']);
    runnerFallsSilent();
    $this->travel(1)->minutes();
    syncServers();
    config(['yak.sandbox.servers' => 'runner-1']);
    passMinutes(1);
    syncServers();

    expect(commandsStarting($ran, 'incus list'))->toHaveCount(2);
})->with(['back' => false, 'added again' => true]);

test('a finished setup queues the copies of the new template', function (): void {
    Queue::fake([CopyTemplateToServerJob::class]);
    Process::fake(['incus *' => Process::result(''), 'git *' => Process::result('')]);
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
