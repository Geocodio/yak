<?php

use App\Enums\RepositoryRole;
use App\Enums\SandboxServerState;
use App\Enums\SandboxWarmupState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Sandboxes\DrainSandboxJob;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\ServerDrain;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateTransfer;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\ExtrasGit;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function (): void {
    Queue::fake();
    Sleep::fake();
    $this->freezeSecond();
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.eviction_grace_minutes' => 10]);
    reachableServer('runner-1');
    $this->server = SandboxServer::factory()->draining()->create(['name' => 'runner-1', 'accepts_threads' => true]);
    $this->admin = User::factory()->admin()->create();
});

function drainThread(array $attributes = []): Thread
{
    return Thread::factory()->create([
        'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999),
        'sandbox_host' => 'runner-1',
        'sandbox_state' => ThreadSandboxState::Paused,
        'last_activity_at' => now(),
        ...$attributes,
    ])->refresh();
}

function advanceDrain(): void
{
    // A minute later in the same second: only the readings must stay fresh.
    app(ServerDrain::class)->advance(test()->server->refresh());
}

/** @return list<int> the threads whose sandbox is queued to go */
function queuedToGo(): array
{
    return Queue::pushed(DrainSandboxJob::class)->map(fn (DrainSandboxJob $job): int => $job->threadId)->all();
}

/** Runs the job that the drain queued, or one for a thread that it did not queue. */
function runDrainJob(Thread $thread): void
{
    $job = Queue::pushed(DrainSandboxJob::class)->last(fn (DrainSandboxJob $job): bool => $job->threadId === $thread->id);

    if ($job === null) {
        $job = new DrainSandboxJob($thread->id, 'runner-1', Str::random());
        Cache::put("server-drain:mark:{$thread->id}", $job->mark, 1200);
    }

    $job->handle(app(ServerDrain::class));
}

function researchChildOf(Thread $parent): Thread
{
    return Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => $parent->sandbox_state]);
}

/** Runs with a sandbox whose git is real. */
function withRealGit(Closure $run): void
{
    $directory = sys_get_temp_dir() . '/yak-drain-' . uniqid();
    mkdir($directory);

    try {
        $git = LocalGitSandboxManager::withRepository($directory);
        app()->instance(SandboxManager::class, $git);
        $run($git);
    } finally {
        File::deleteDirectory($directory);
    }
}

/** @return array{working: int, idle: int, reviews: int, held: list<array<string, mixed>>} */
function drainStatus(?User $viewer = null): array
{
    return app(ServerDrain::class)->status('runner-1', $viewer ?? test()->admin);
}

/** A sandbox whose git is real, with work in it that GitHub does not accept. */
function sandboxThatCannotPush(string $directory): LocalGitSandboxManager
{
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    $git->rejectPushes();
    file_put_contents("{$git->workspace}/work.txt", 'precious');

    return $git;
}

it('queues three sandboxes at a time, the one that is unused for the longest time first, also right after it was used', function (): void {
    $threads = collect([5, 1, 3, 0, 2])->map(fn (int $minutes): Thread => drainThread(['last_activity_at' => now()->subMinutes($minutes)]));

    advanceDrain();
    advanceDrain();

    expect(queuedToGo())->toBe([$threads[0]->id, $threads[2]->id, $threads[4]->id]);

    runDrainJob($threads[0]);
    advanceDrain();

    expect(queuedToGo())->toHaveCount(4)->and(queuedToGo()[3])->toBe($threads[1]->id);
});

it('runs in the minute command, on a server that drains only', function (): void {
    Process::fake();
    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    reachableServer('runner-2');
    SandboxServer::factory()->create(['name' => 'runner-2']);
    $thread = drainThread();
    drainThread(['sandbox_host' => 'runner-2']);
    drainThread(['sandbox_host' => null]);

    $this->artisan('yak:sandbox-servers')->assertSuccessful();

    expect(queuedToGo())->toBe([$thread->id]);
});

it('takes sandboxes of every state, and of closed threads', function (array $attributes): void {
    $thread = drainThread($attributes);

    advanceDrain();

    expect(queuedToGo())->toBe([$thread->id]);
})->with([
    'running' => [['sandbox_state' => ThreadSandboxState::Running]],
    'stopped' => [['sandbox_state' => ThreadSandboxState::Stopped]],
    'closed' => [['sandbox_state' => ThreadSandboxState::Stopped, 'status' => 'closed']],
    'a copy that could not be deleted' => [['sandbox_state' => ThreadSandboxState::Destroyed]],
]);

it('leaves a sandbox that somebody uses', function (Closure $use): void {
    $thread = drainThread(['sandbox_state' => ThreadSandboxState::Running]);
    $use($thread);

    advanceDrain();
    runDrainJob($thread);

    expect(queuedToGo())->toBe([])->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
})->with([
    'a turn' => fn (Thread $thread) => $thread->update(['lock_holder' => ThreadLockHolder::Sandbox]),
    'a terminal' => fn (Thread $thread) => app(ThreadSandbox::class)->markSessionOpen($thread),
    'work after a turn' => fn (Thread $thread) => app(ThreadSandbox::class)->holdAwake($thread, 60),
    'a preview' => fn (Thread $thread) => $thread->update(['preview_last_request_at' => now()]),
    'a preview that starts' => fn () => test()->partialMock(ThreadPreviewDevServer::class)->shouldReceive('isStarting')->andReturnTrue(),
]);

it('leaves a sandbox that a sub-thread of its thread uses, and says why', function (Closure $use, string $reason): void {
    $parent = drainThread(['sandbox_state' => ThreadSandboxState::Running]);
    $use(researchChildOf($parent));

    advanceDrain();
    runDrainJob($parent);

    expect(queuedToGo())->toBe([])
        ->and($parent->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(array_column(drainStatus()['held'], 'reason', 'id'))->toBe([$parent->id => $reason]);
})->with([
    'a terminal' => [fn (Thread $child) => app(ThreadSandbox::class)->markSessionOpen($child), 'A terminal or editor is open in it.'],
    'work after a turn' => [fn (Thread $child) => app(ThreadSandbox::class)->holdAwake($child, 60), 'Yak still finishes work in it.'],
    'a preview' => [fn (Thread $child) => $child->update(['preview_last_request_at' => now()]), 'Its preview is in use. Yak waits at most 30 minutes for it.'],
    'a preview that starts' => [fn (Thread $child) => test()->partialMock(ThreadPreviewDevServer::class)->shouldReceive('isStarting')->andReturnUsing(fn (Thread $thread): bool => $thread->is($child)), 'Its preview is in use. Yak waits at most 30 minutes for it.'],
]);

it('names no preview after the half hour', function (): void {
    drainThread(['preview_last_request_at' => now()]);
    $this->server->update(['draining_since' => now()->subMinutes(30)]);

    expect(drainStatus())->toMatchArray(['idle' => 1, 'held' => []]);
});

it('leaves a stopped sandbox that is about to wake', function (): void {
    drainThread(['sandbox_state' => ThreadSandboxState::Stopped, 'place_taken_at' => now()]);

    advanceDrain();

    expect(queuedToGo())->toBe([])->and(drainStatus())->toMatchArray(['working' => 1, 'idle' => 0]);
});

it('waits half an hour for a preview, and no longer', function (int $minutes, int $queued): void {
    drainThread(['preview_last_request_at' => now()]);
    $this->server->update(['draining_since' => now()->subMinutes($minutes)]);

    advanceDrain();

    expect(queuedToGo())->toHaveCount($queued);
})->with([[29, 0], [30, 1]]);

it('does nothing while the server does not answer', function (Closure $silence): void {
    $thread = drainThread();
    SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1']);
    $silence();

    advanceDrain();
    runDrainJob($thread);

    Queue::assertNothingPushed();
    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)->and(SandboxWarmup::count())->toBe(1);
})->with([
    'no reading' => fn () => app('test.reachable-servers')->offsetUnset('broker:host@runner-1'),
    'Incus hangs' => fn () => app(SandboxServers::class)->pause('runner-1'),
]);

it('deletes the warm sandboxes first, and leaves one that a thread claimed or adopted', function (): void {
    $warm = SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1']);
    $claimed = SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1', 'thread_id' => Thread::factory()->create()->id]);
    $elsewhere = SandboxWarmup::factory()->create();

    advanceDrain();

    Queue::assertPushed(DeleteWarmSandboxJob::class, 1);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job): bool => $job->container === $warm->container && $job->server === 'runner-1');
    expect(SandboxWarmup::query()->orderBy('id')->pluck('id')->all())->toBe([$claimed->id, $elsewhere->id]);
});

it('deletes the sandbox, so the thread belongs to no server', function (): void {
    $thread = drainThread();

    runDrainJob($thread);

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->sandbox_host)->toBeNull()
        ->and(app(ServerDrain::class)->isEmpty('runner-1'))->toBeTrue();
});

it('changes nothing when the server was used again before the job ran', function (): void {
    $thread = drainThread();
    app(ServerDrain::class)->stop($this->server);

    runDrainJob($thread);

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

it('offers a sandbox again when its job got lost', function (): void {
    $thread = drainThread();
    advanceDrain();

    $this->travel(7)->hours();
    reachableServer('runner-1');
    advanceDrain();

    expect(queuedToGo())->toBe([$thread->id, $thread->id]);
});

it('does not queue a sandbox twice, or a fourth one, while the jobs wait for hours', function (): void {
    foreach (range(1, 4) as $minutes) {
        drainThread(['last_activity_at' => now()->subMinutes($minutes)]);
    }
    advanceDrain();

    $this->travel(5)->hours();
    reachableServer('runner-1');
    advanceDrain();

    expect(queuedToGo())->toHaveCount(3);
});

it('ends a job that is not the one that the drain waits for, and keeps the mark of the other', function (Closure $meddle, string $mark): void {
    $thread = drainThread();
    Cache::put("server-drain:mark:{$thread->id}", 'first', 1200);
    $marks = [];
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andReturnUsing(function () use ($meddle, $thread, $mark, &$marks): void {
        $marks[] = Cache::get("server-drain:mark:{$thread->id}");

        // The first job runs now, and the other one comes in between.
        if (count($marks) === 1) {
            $meddle(new DrainSandboxJob($thread->id, 'runner-1', $mark));
            $marks[] = Cache::get("server-drain:mark:{$thread->id}");
            advanceDrain();
        }
    });

    (new DrainSandboxJob($thread->id, 'runner-1', 'first'))->handle(app(ServerDrain::class));

    expect($marks)->toBe(['first', 'first'])
        ->and(queuedToGo())->toBe([])
        ->and(Cache::has("server-drain:mark:{$thread->id}"))->toBeFalse()
        ->and(drainStatus()['held'])->toBe([]);
})->with([
    'a job of an earlier mark' => [fn (DrainSandboxJob $job) => $job->handle(app(ServerDrain::class)), 'old'],
    'the same job again' => [fn (DrainSandboxJob $job) => $job->handle(app(ServerDrain::class)), 'first'],
    'an earlier job that failed' => [fn (DrainSandboxJob $job) => $job->failed(new TimeoutExceededException), 'old'],
    'the same job, refused because it was tried before' => [fn (DrainSandboxJob $job) => $job->failed(new MaxAttemptsExceededException), 'first'],
]);

it('tries again at once after somebody who came in between has left', function (): void {
    $thread = drainThread();
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')
        ->andReturnUsing(fn () => app(ThreadSandbox::class)->markSessionOpen($thread));
    advanceDrain();
    runDrainJob($thread);

    expect(drainStatus()['held'][0]['reason'])->toBe('A terminal or editor is open in it.');

    Cache::forget("thread-sandbox:session:{$thread->id}");
    advanceDrain();

    expect(queuedToGo())->toBe([$thread->id, $thread->id]);
});

it('starts no job whose mark ran out', function (): void {
    $thread = drainThread();

    (new DrainSandboxJob($thread->id, 'runner-1', 'gone'))->handle(app(ServerDrain::class));

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

it('keeps a sandbox whose conversation cannot be saved, says why, and tries again after an hour', function (): void {
    $thread = drainThread();
    $this->mock(SessionFileSync::class)->shouldReceive('syncFromSandbox')->once()->andThrow(new RuntimeException('no store'));

    runDrainJob($thread);
    advanceDrain();

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(array_column(drainStatus()['held'], 'reason'))->toBe(['Yak could not save its conversation. Yak tries again every hour.'])
        ->and(queuedToGo())->toBe([]);

    $this->travel(62)->minutes();
    reachableServer('runner-1');
    advanceDrain();
    expect(queuedToGo())->toBe([$thread->id]);
});

it('keeps a sandbox whose work cannot be pushed, says why, and lets others go first', function (): void {
    $directory = sys_get_temp_dir() . '/yak-drain-' . uniqid();
    mkdir($directory);

    try {
        $git = sandboxThatCannotPush($directory);
        $thread = drainThread(['title' => 'Fix the invoice export', 'branch' => $git->branch, 'last_activity_at' => now()->subDay()]);

        runDrainJob($thread);
        advanceDrain();

        expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
            ->and(array_column($git->calls, 'operation'))->not->toContain('destroy')
            ->and(queuedToGo())->toBe([]);
        $status = drainStatus();
        expect($status)->toMatchArray(['working' => 0, 'idle' => 0, 'reviews' => 0])
            ->and($status['held'])->toHaveCount(1)
            ->and($status['held'][0])->toMatchArray(['id' => $thread->id, 'title' => 'Fix the invoice export', 'url' => route('threads.show', $thread)])
            ->and($status['held'][0]['reason'])->toStartWith('Yak could not push its work: ')->toContain('rejected')->toEndWith('. Yak tries again every hour.')
            ->and(app(ServerDrain::class)->isEmpty('runner-1'))->toBeFalse();

        $this->travel(61)->minutes();
        reachableServer('runner-1');
        advanceDrain();

        expect(queuedToGo())->toBe([$thread->id]);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('waits an hour from the failed push, also when it failed before the drain, and names the error until then', function (): void {
    withRealGit(function (LocalGitSandboxManager $git): void {
        $git->rejectPushes();
        file_put_contents("{$git->workspace}/work.txt", 'precious');
        $thread = drainThread(['branch' => $git->branch]);
        app(ThreadSandbox::class)->stop($thread, true);

        $this->travel(50)->minutes();
        reachableServer('runner-1');
        advanceDrain();
        runDrainJob($thread);

        $this->travel(10)->minutes();
        reachableServer('runner-1');
        advanceDrain();
        expect(drainStatus()['held'][0]['reason'])->toStartWith('Yak could not push its work: ')->toContain('rejected')->toEndWith('. Yak tries again every hour.');
        $before = count(queuedToGo());

        $this->travel(2)->minutes();
        reachableServer('runner-1');
        advanceDrain();

        expect(queuedToGo())->toHaveCount($before + 1)->and(drainStatus()['held'])->toBe([]);
    });
});

it('does not say that a push failed after a later one took the work', function (): void {
    withRealGit(function (LocalGitSandboxManager $git): void {
        $git->rejectPushes();
        file_put_contents("{$git->workspace}/work.txt", 'precious');
        $thread = drainThread(['branch' => $git->branch]);
        $primary = ThreadRepository::factory()->role(RepositoryRole::Primary)->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'branch' => $git->branch, 'sandbox_path' => $git->workspace, 'last_pushed_sha' => 'aaa1111']);
        $extra = ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'sandbox_path' => '/missing', 'last_pushed_sha' => 'bbb1111']);
        runDrainJob($thread);

        $extra->recordPush($thread, 'bbb2222');
        expect(drainStatus()['held'][0]['reason'])->toStartWith('Yak could not push its work');

        $primary->recordPush($thread, 'aaa2222');
        advanceDrain();

        // The sandbox itself still waits for the hour after the failure.
        expect(drainStatus()['held'][0]['reason'])->toBe('Its work is pushed now. Yak tries again within an hour to delete its sandbox.')
            ->and(queuedToGo())->toBe([]);
    });
});

it('names a private thread to an admin, but no thread in a repository that they cannot open', function (): void {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $directory = sys_get_temp_dir() . '/yak-drain-' . uniqid();
    mkdir($directory);

    try {
        $git = sandboxThatCannotPush($directory);
        $thread = drainThread(['title' => 'Buy the competitor', 'branch' => $git->branch, 'publish_acknowledged_at' => now(), 'visibility' => 'private', 'owner_user_id' => $jane->id]);
        runDrainJob($thread);

        $held = drainStatus()['held'][0];
        expect($held)->toMatchArray(['title' => 'Buy the competitor', 'url' => route('threads.show', $thread)])
            ->and($held['reason'])->toStartWith('Yak could not push its work: ');

        Repository::factory()->create(['slug' => $thread->repo, 'github_visibility' => 'private']);
        askGitHubWhoOpensRepositories();
        expect(drainStatus()['held'])->toBe([[
            'id' => $thread->id, 'title' => 'A thread of Jane Cooper', 'url' => null,
            'reason' => 'Yak could not push its work. Yak tries again every hour.',
        ]]);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('keeps the work of a repository that became public, and does not try it each minute', function (): void {
    $directory = sys_get_temp_dir() . '/yak-drain-' . uniqid();
    mkdir($directory);

    try {
        $git = sandboxThatCannotPush($directory);
        $repository = Repository::factory()->create(['github_visibility' => 'private']);
        $thread = drainThread(['repo' => $repository->slug, 'branch' => $git->branch]);
        $repository->update(['github_visibility' => 'public']);

        runDrainJob($thread);
        advanceDrain();

        expect(array_column($git->calls, 'operation'))->not->toContain('destroy')
            ->and(queuedToGo())->toBe([])
            ->and(drainStatus()['held'][0]['reason'])->toBe('Its repository is public now, so Yak does not push its work. Delete the thread when nobody needs that work.');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('waits with a sandbox that something else holds, so others get their turn', function (): void {
    $thread = drainThread();
    $lock = Cache::lock("thread-sandbox:{$thread->id}", 60);
    $lock->get();

    runDrainJob($thread);
    $lock->release();
    advanceDrain();

    expect(queuedToGo())->toBe([])->and(drainStatus())->toMatchArray(['idle' => 1, 'held' => []]);

    $this->travel(11)->minutes();
    reachableServer('runner-1');
    $lock->get();
    runDrainJob($thread);

    expect(drainStatus()['held'][0]['reason'])->toBe('Yak tried twice and could not delete its sandbox yet. Yak tries again in a few minutes.');
});

it('keeps changed files that are not on a branch, says so, and leaves the other sweeps their rule', function (array $attributes): void {
    withRealGit(function (LocalGitSandboxManager $git) use ($attributes): void {
        file_put_contents("{$git->workspace}/notes.txt", 'precious');
        $thread = drainThread(['branch' => null, 'sandbox_state' => ThreadSandboxState::Stopped, ...$attributes]);

        runDrainJob($thread);
        advanceDrain();

        expect(array_column($git->calls, 'operation'))->not->toContain('destroy')
            ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
            ->and(queuedToGo())->toBe([])
            ->and(drainStatus()['held'][0]['reason'])->toBe('It has changed files that are not on a branch. They stay until the thread continues or is deleted.');

        app(ThreadSandbox::class)->destroy($thread);

        expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
    });
})->with([
    'a repository' => [[]],
    'no repository' => [['repo' => Repository::WORKSPACE_SLUG]],
]);

it('keeps a sandbox whose git does not answer', function (): void {
    withRealGit(function (LocalGitSandboxManager $git): void {
        $git->failCommand('git status');
        $thread = drainThread(['branch' => $git->branch]);

        runDrainJob($thread);

        expect(array_column($git->calls, 'operation'))->not->toContain('destroy')
            ->and(drainStatus()['held'][0]['reason'])->toContain('index file corrupt');
    });
});

it('names the work of another repository that is public', function (): void {
    withRealGit(function (LocalGitSandboxManager $git): void {
        $thread = drainThread(['branch' => $git->branch]);
        $lib = Repository::factory()->create(['github_visibility' => 'public']);
        $path = "{$git->workspace}/ignored.log";
        Process::run(['git', 'clone', ExtrasGit::seedBare(dirname($git->bare), 'lib'), $path])->throw();
        Process::path($path)->run(['git', 'checkout', '-b', $git->branch])->throw();
        file_put_contents("{$path}/extra.txt", 'precious');
        ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => $lib->slug, 'branch' => $git->branch, 'sandbox_path' => $path]);

        runDrainJob($thread);

        expect(array_column($git->calls, 'operation'))->not->toContain('destroy')
            ->and(drainStatus()['held'][0]['reason'])->toBe('It has work for another repository that is public, so Yak does not push that work. Delete the thread when nobody needs it.');
    });
});

it('keeps the private work that its owner did not publish', function (): void {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $thread = drainThread([
        'visibility' => 'private', 'owner_user_id' => $jane->id, 'sandbox_state' => ThreadSandboxState::Stopped,
        'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE,
    ]);

    advanceDrain();
    runDrainJob($thread);

    expect(queuedToGo())->toBe([])
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(drainStatus()['held'][0]['reason'])->toBe('It has work that is not published. Jane can publish it, or delete the thread.');

    $thread->update(['unpushed_commits_error' => null]);
    advanceDrain();

    expect(queuedToGo())->toBe([$thread->id]);
});

it('names a sandbox that could not be deleted, and tries it again later', function (): void {
    Exceptions::fake();
    $thread = drainThread();
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new RuntimeException('Incus failed'));

    runDrainJob($thread);
    advanceDrain();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Incus failed');
    expect(queuedToGo())->toBe([])->and(drainStatus()['held'][0]['reason'])->toBe('Yak could not delete its sandbox. Yak tries again in a few minutes.');

    $this->travel(11)->minutes();
    reachableServer('runner-1');
    advanceDrain();

    expect(queuedToGo())->toBe([$thread->id]);
});

it('says so when a job was stopped', function (): void {
    $thread = drainThread();

    advanceDrain();

    Queue::pushed(DrainSandboxJob::class)->sole()->failed(new TimeoutExceededException);

    expect(drainStatus()['held'][0]['reason'])->toStartWith('Yak could not delete its sandbox.');
});

it('counts what is left, a shared sandbox once', function (): void {
    $parent = drainThread(['sandbox_state' => ThreadSandboxState::Running, 'lock_holder' => ThreadLockHolder::Sandbox]);
    Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->create(['sandbox_host' => 'runner-1', 'place_taken_at' => now()]);
    drainThread(['sandbox_state' => ThreadSandboxState::Stopped]);
    drainThread();
    SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1']);
    SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1', 'state' => SandboxWarmupState::Adopted, 'thread_id' => $parent->id]);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'sandbox_host' => 'runner-1']);

    expect(drainStatus())->toBe(['working' => 2, 'idle' => 3, 'reviews' => 1, 'held' => []])
        ->and(app(ServerDrain::class)->sandboxCount('runner-1'))->toBe(3);
});

it('is not empty while something names the server', function (Closure $make, bool $isEmpty): void {
    $make();

    expect(app(ServerDrain::class)->isEmpty('runner-1'))->toBe($isEmpty);
})->with([
    'nothing' => [fn () => null, true],
    'a thread' => [fn () => drainThread(['sandbox_state' => ThreadSandboxState::Stopped]), false],
    'a thread that starts' => [fn () => Thread::factory()->create(['sandbox_host' => 'runner-1', 'place_taken_at' => now()]), false],
    'a warm sandbox' => [fn () => SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1']), false],
    'the row of an adopted one' => [fn () => SandboxWarmup::factory()->create(['sandbox_host' => 'runner-1', 'state' => SandboxWarmupState::Adopted]), true],
    'a review' => [fn () => YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'sandbox_host' => 'runner-1']), false],
    'a review that ended' => [fn () => YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Success, 'sandbox_host' => 'runner-1']), true],
    'another server' => [fn () => drainThread(['sandbox_host' => 'runner-2']), true],
]);

it('copies no template to a server that drains, and copies again at once with "Use again"', function (): void {
    Process::fake();
    $this->artisan('yak:sandbox-servers')->assertSuccessful();
    Queue::assertNotPushed(CopyTemplateToServerJob::class);

    app(ServerDrain::class)->stop($this->server);
    $this->artisan('yak:sandbox-servers')->assertSuccessful();
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);

    // The job was queued, and then the server drains.
    app(ServerDrain::class)->start($this->server->refresh());
    $copy = SandboxTemplateCopy::query()->sole();
    $run = ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'pending']);
    $this->mock(TemplateTransfer::class)->shouldNotReceive('copy');
    app()->call([new CopyTemplateToServerJob($copy->id, $run->id), 'handle']);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($run->refresh()->status)->toBe('failed');

    app(ServerDrain::class)->stop($this->server->refresh());
    expect(app(TemplateCopies::class)->sync('runner-1'))->toHaveCount(1);
});

it('keeps the time of the first press', function (): void {
    $server = SandboxServer::factory()->create(['name' => 'runner-2']);
    $drain = app(ServerDrain::class);

    $drain->start($server);
    $startedAt = $server->refresh()->draining_since;
    $this->travel(5)->minutes();
    $drain->start($server);

    expect($server->refresh()->state)->toBe(SandboxServerState::Draining)->and($server->draining_since)->toEqual($startedAt);
});
