<?php

use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSecret;
use App\Models\User;
use App\Services\Datasets\DatasetClones;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Tests\Support\ExtrasGit;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->directory = sys_get_temp_dir() . '/yak-removal-' . uniqid();
    mkdir($this->directory, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->directory);
    app()->instance(SandboxManager::class, $this->git);
});

afterEach(fn () => File::deleteDirectory($this->directory));

function removalThread(LocalGitSandboxManager $git, array $attributes = []): Thread
{
    return Thread::factory()->create([
        'repo' => 'acme/app',
        'sandbox_container' => 'yak-thread-1',
        'sandbox_state' => ThreadSandboxState::Running,
        'runner_state' => RunnerState::None,
        'branch' => $git->branch,
        ...$attributes,
    ]);
}

/** A thread that the 72 hour sweep destroys. */
function removalStaleThread(LocalGitSandboxManager $git): Thread
{
    return removalThread($git, ['sandbox_state' => ThreadSandboxState::Stopped, 'last_activity_at' => now()->subHours(73)]);
}

/** A second repository in the sandbox, with an edited and a new file. */
function removalExtra(Thread $thread, LocalGitSandboxManager $git, string $directory, string $role): string
{
    Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib']);
    $bare = ExtrasGit::seedBare($directory, 'lib');
    $path = "{$directory}/workspace/extras/lib";
    Process::run(['git', 'clone', $bare, $path])->throw();
    Process::path($path)->run(['git', 'checkout', '-b', $git->branch])->throw();
    file_put_contents("{$path}/README.md", "extra edit\n");
    file_put_contents("{$path}/extra-new.txt", "extra untracked\n");
    ThreadRepository::factory()->{$role}()->create([
        'thread_id' => $thread->id,
        'repo' => 'acme/lib',
        'branch' => $role === 'changes' ? $git->branch : null,
        'sandbox_path' => $path,
    ]);

    return $bare;
}

/** @return list<string> */
function removalOperations(LocalGitSandboxManager $git): array
{
    return array_values(array_filter(array_column($git->calls, 'operation'), fn (string $operation): bool => $operation !== 'exec'));
}

test('destroy pushes the work first, revokes the placeholders of every thread in the container and deletes it', function () {
    $thread = removalThread($this->git);
    $sharer = removalThread($this->git);
    $revoked = [];
    $this->mock(AuthProxyPlaceholders::class)->shouldReceive('revoke')->andReturnUsing(function (Thread $given) use (&$revoked): void {
        $revoked[] = $given->id;
    });
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    app(ThreadSandbox::class)->destroy($thread);

    expect($this->git->git(['show', "{$this->git->branch}:work.txt"]))->toBe('precious')
        ->and(removalOperations($this->git))->toBe(['destroy'])
        ->and($revoked)->toBe([$thread->id, $sharer->id])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($sharer->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('destroy without keeping the work, or of a clean sandbox, pushes nothing', function (bool $preserveWork, bool $isDirty) {
    $thread = removalThread($this->git);
    if ($isDirty) {
        file_put_contents("{$this->git->workspace}/work.txt", 'discarded');
    }

    app(ThreadSandbox::class)->destroy($thread, $preserveWork);

    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('')
        ->and(removalOperations($this->git))->toBe(['destroy'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->fresh()->wip_commit_sha)->toBeNull();
})->with(['discarded' => [false, true], 'clean' => [true, false]]);

test('destroy of a stopped sandbox starts it to keep the work', function () {
    $thread = removalThread($this->git, ['sandbox_state' => ThreadSandboxState::Stopped]);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    app(ThreadSandbox::class)->destroy($thread);

    expect(removalOperations($this->git))->toBe(['start', 'destroy'])
        ->and($this->git->git(['show', "{$this->git->branch}:work.txt"]))->toBe('precious');
});

test('an eviction stop pushes the work of every changes repository first', function () {
    $thread = removalThread($this->git);
    $bare = removalExtra($thread, $this->git, $this->directory, 'changes');
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    app(ThreadSandbox::class)->stop($thread, true);

    expect($this->git->git(['show', "{$this->git->branch}:work.txt"]))->toBe('precious')
        ->and(trim(Process::path($bare)->run(['git', 'show', "{$this->git->branch}:extra-new.txt"])->output()))->toBe('extra untracked')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a failed push keeps the sandbox and backs off both stop and destroy for an hour', function () {
    $thread = removalThread($this->git);
    $this->git->rejectPushes();
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    app(ThreadSandbox::class)->stop($thread, true);
    $callsAfterFirstAttempt = count($this->git->calls);
    app(ThreadSandbox::class)->stop($thread->fresh(), true);
    app(ThreadSandbox::class)->destroy($thread->fresh());

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($this->git->calls)->toHaveCount($callsAfterFirstAttempt);

    $this->travel(61)->minutes();
    app(ThreadSandbox::class)->destroy($thread->fresh());

    expect(count($this->git->calls))->toBeGreaterThan($callsAfterFirstAttempt)
        ->and(removalOperations($this->git))->not->toContain('destroy')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

test('uncommitted and untracked work survives the 72 hour destroy and the restore', function () {
    file_put_contents("{$this->git->workspace}/README.md", "edited but never committed\n");
    file_put_contents("{$this->git->workspace}/untracked.txt", "brand new\n");
    $thread = removalStaleThread($this->git);

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($this->git->git(['show', "{$this->git->branch}:untracked.txt"]))->toBe('brand new');

    // The container is gone: the next one starts from a clean checkout of main.
    $this->git->git(['reset', '--hard'], $this->git->workspace);
    $this->git->git(['clean', '-fd'], $this->git->workspace);
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    $this->git->git(['branch', '-D', $this->git->branch], $this->git->workspace);

    expect(app(ThreadSandbox::class)->ensureAwake($thread->fresh())->ready)->toBeTrue()
        ->and(file_get_contents("{$this->git->workspace}/untracked.txt"))->toBe("brand new\n")
        ->and(file_get_contents("{$this->git->workspace}/README.md"))->toBe("edited but never committed\n")
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

test('the sweep keeps a sandbox whose work cannot be pushed', function (string $where) {
    $thread = removalStaleThread($this->git);
    if ($where === 'primary') {
        file_put_contents("{$this->git->workspace}/untracked.txt", "brand new\n");
        $this->git->rejectPushes();
    } else {
        $bare = removalExtra($thread, $this->git, $this->directory, 'changes');
        file_put_contents("{$bare}/hooks/pre-receive", "#!/bin/sh\nexit 1\n");
        chmod("{$bare}/hooks/pre-receive", 0755);
    }

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect(removalOperations($this->git))->not->toContain('destroy')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
})->with(['primary', 'a changes repository']);

test('the sweep pushes a changes repository and leaves a context repository alone', function (string $role, bool $isPushed) {
    $thread = removalStaleThread($this->git);
    $bare = removalExtra($thread, $this->git, $this->directory, $role);

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(trim(Process::path($bare)->run(['git', 'log', '--all', '--format=%h', '--', 'extra-new.txt'])->output()) !== '')->toBe($isPushed);
})->with(['changes' => ['changes', true], 'context' => ['context', false]]);

test('work that waits for the owner of a private thread is neither pushed nor destroyed, and the sandbox is not woken again', function () {
    $thread = removalThread($this->git, ['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    app(ThreadSandbox::class)->destroy($thread);
    $callsAfterFirstAttempt = count($this->git->calls);
    app(ThreadSandbox::class)->destroy($thread->fresh());

    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('')
        ->and(removalOperations($this->git))->toBe(['stop'])
        ->and($this->git->calls)->toHaveCount($callsAfterFirstAttempt)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('closing a thread does not push unsaved work that holds a key Claude could see', function () {
    $thread = removalThread($this->git);
    $secret = ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id]);
    file_put_contents("{$this->git->workspace}/work.txt", 'real-key-123456');

    app(ThreadCloser::class)->close($thread, 'manual');

    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($secret->refresh()->value)->toBe('real-key-123456');
});

test('a strict destroy leaves a sandbox that somebody uses, also from a sub-thread', function (bool $isChild, Closure $use) {
    $thread = removalThread($this->git);
    $user = $isChild ? Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]) : $thread;
    $use($user);

    app(ThreadSandbox::class)->destroy($thread, isStrict: true);

    expect(removalOperations($this->git))->toBe([])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
})->with(['the thread' => false, 'a sub-thread' => true])->with([
    'a terminal' => [fn (Thread $thread) => app(ThreadSandbox::class)->markSessionOpen($thread)],
    'work after a turn' => [fn (Thread $thread) => app(ThreadSandbox::class)->holdAwake($thread, 60)],
]);

test('a strict destroy leaves a sandbox that somebody opens while its work is saved', function () {
    $thread = removalThread($this->git, ['sandbox_state' => ThreadSandboxState::Paused]);
    $this->mock(SessionFileSync::class)->shouldReceive('syncFromSandbox')->once()
        ->andReturnUsing(fn () => app(ThreadSandbox::class)->markSessionOpen($thread));

    app(ThreadSandbox::class)->destroy($thread, isStrict: true);

    expect(removalOperations($this->git))->toBe(['resume', 'pause'])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('a conversation that cannot be saved keeps the sandbox from a strict destroy only', function () {
    $thread = removalThread($this->git, ['sandbox_state' => ThreadSandboxState::Paused]);
    $this->mock(SessionFileSync::class)->shouldReceive('syncFromSandbox')->twice()->andThrow(new RuntimeException('no store'));

    app(ThreadSandbox::class)->destroy($thread, isStrict: true);

    expect(removalOperations($this->git))->toBe(['resume', 'pause'])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('a strict destroy never deletes a sandbox that could not be checked for work', function () {
    $thread = removalThread($this->git, ['sandbox_state' => ThreadSandboxState::Stopped]);
    Repository::query()->where('slug', $thread->repo)->exists() || Repository::factory()->create(['slug' => $thread->repo]);
    Cache::put("thread-sandbox:data-stuck:{$thread->id}", now()->subDays(2)->getTimestamp());
    $this->partialMock(DatasetClones::class)->shouldReceive('refresh')->andThrow(new DatasetCommandFailed('The copy could not leave.'));

    app(ThreadSandbox::class)->destroy($thread, isStrict: true);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});
