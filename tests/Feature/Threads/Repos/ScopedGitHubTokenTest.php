<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Enums\TeleportState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/RepoTokenHelpers.php';

beforeEach(function () {
    $this->world = repoTokenWorld();
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
});

function scopedRunningThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box', ...$attributes]);
}

it('limits the token to the repositories and permissions asked for', function () {
    $token = app(AppService::class)->getScopedInstallationToken(42, ['app', 'lib'], ['contents' => 'write', 'metadata' => 'read']);

    expect($token)->toBe('write-1')
        ->and($this->world->asked)->toBe([['repositories' => ['app', 'lib'], 'permissions' => ['contents' => 'write', 'metadata' => 'read']]]);
});

it('refuses an empty repository list without calling GitHub', function () {
    expect(fn () => app(AppService::class)->getScopedInstallationToken(42, [], ['contents' => 'write']))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('refuses a token that is wider than asked for', function (array $repositories, string $selection, array $permissions, string $message) {
    Http::fake(['api.github.com/app/installations/43/access_tokens' => Http::response(['token' => 'ghs_wide', 'repository_selection' => $selection, 'repositories' => $repositories, 'permissions' => $permissions], 201)]);

    expect(fn () => app(AppService::class)->getScopedInstallationToken(43, ['app'], ['contents' => 'write']))->toThrow(RuntimeException::class, $message);
})->with([
    'a repository that was not asked for' => [[['name' => 'app'], ['name' => 'secrets']], 'selected', ['contents' => 'write'], 'not limited to the requested repositories'],
    'installation wide' => [[], 'all', ['contents' => 'write'], 'not limited to the requested repositories'],
    'a wider permission' => [[['name' => 'app']], 'selected', ['contents' => 'write', 'administration' => 'write'], 'wider permissions'],
]);

it('adds workflows write to the git token once the installation has accepted it', function () {
    Cache::put('github-installation-permissions:42', ['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write'], 600);

    app(ThreadGitHubCredentials::class)->install(scopedRunningThread());

    expect($this->world->asked[0]['permissions'])->toBe(['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write'])
        ->and($this->world->asked[1]['permissions'])->not->toHaveKey('workflows');
});

it('writes nothing into the sandbox when GitHub widens the scope', function () {
    $this->world->isWidened = true;

    expect(fn () => app(ThreadGitHubCredentials::class)->install(scopedRunningThread()))->toThrow(RuntimeException::class, 'not limited to the requested repositories');
    expect($this->world->git)->toBe([])->and($this->world->gh)->toBe([]);
});

it('does nothing without a configured installation', function () {
    config()->set('yak.channels.github.installation_id', 0);

    app(ThreadGitHubCredentials::class)->install(scopedRunningThread());

    Http::assertNothingSent();
});

it('names the thread repositories in the git token and every private one in the gh token, and passes both on stdin', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    foreach (['acme/lib', 'acme/docs'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    }
    $this->world->installationRepositories = ['acme/app' => true, 'acme/lib' => true, 'acme/docs' => true];
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib']);

    app(ThreadGitHubCredentials::class)->install($thread);

    [$git, $gh] = $this->world->asked;
    expect($git['repositories'])->toEqualCanonicalizing(['app', 'lib'])
        ->and($git['permissions'])->toBe(['contents' => 'write', 'metadata' => 'read'])
        ->and($gh['repositories'])->toEqualCanonicalizing(['app', 'lib', 'docs'])
        ->and($gh['permissions'])->toBe(['contents' => 'read', 'issues' => 'write', 'metadata' => 'read', 'pull_requests' => 'write']);

    $execs = collect($sandbox->calls)->where('operation', 'exec');
    expect($execs->pluck('arguments.stdin')->filter()->values()->all())->toBe(['write-1', 'ghs_bot']);
    $execs->each(function (array $call) {
        $command = implode(' ', $call['arguments']['command']);
        expect($command)->not->toContain('write-1')->and($command)->not->toContain('ghs_');
    });
});

it('never names a public repository in the tokens of a thread that works with private ones', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    // GitHub still lists it as private: what Yak stores wins.
    $this->world->installationRepositories = ['acme/app' => true, 'acme/open' => true];
    $thread = scopedRunningThread();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/open']);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(array_column($this->world->asked, 'repositories'))->toBe([['app'], ['app']]);
});

it('names only its own repository in the tokens of a thread with public repository limits', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $this->world->installationRepositories = ['acme/app' => true, 'acme/docs' => true];
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);
    $thread = scopedRunningThread();

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(array_column($this->world->asked, 'repositories'))->toBe([['app'], ['app']]);
});

it('lets gh read only what everyone who sees the thread can open', function () {
    askGitHubWhoOpensRepositories();
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    $this->world->installationRepositories = ['acme/app' => true, 'acme/docs' => true, 'acme/secret' => true];
    [$jane, $priya] = [User::factory()->create(), User::factory()->create()];
    letOpen($docs, RepositoryPermission::Read, $jane, $priya);
    letOpen($secret, RepositoryPermission::Read, $jane);
    letOpen(Repository::query()->where('slug', 'acme/app')->sole(), RepositoryPermission::Write, $jane, $priya);

    app(ThreadGitHubCredentials::class)->install(scopedRunningThread(['visibility' => ThreadVisibility::Team]));

    expect($this->world->asked[1]['repositories'])->toEqualCanonicalizing(['app', 'docs']);
});

it('takes the git login back after `gh auth setup-git` replaced it with two entries', function () {
    $config = tempnam(sys_get_temp_dir(), 'yak-gitconfig-');
    file_put_contents($config, "[credential \"https://github.com\"]\n\thelper = \n\thelper = !/usr/bin/gh auth git-credential\n");
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command) => $command[0] === 'git'
        ? Process::env(['GIT_CONFIG_GLOBAL' => $config])->run($command)
        : Process::result());
    $sandboxes->shouldReceive('containerName')->andReturn('box');
    app()->instance(SandboxManager::class, $sandboxes);

    app(ThreadGitHubCredentials::class)->install(scopedRunningThread());

    $helpers = (string) file_get_contents($config);
    unlink($config);

    expect(substr_count($helpers, 'helper ='))->toBe(1)
        ->and($helpers)->toContain('git-token')
        ->and($helpers)->not->toContain('gh auth');
});

it('replaces sandbox tokens only once they may have expired', function () {
    $thread = scopedRunningThread();
    $credentials = app(ThreadGitHubCredentials::class);

    $credentials->ensureFresh($thread);
    $credentials->ensureFresh($thread);
    expect($this->world->gitTokens)->toBe(1);

    $this->travel(46)->minutes();
    $credentials->ensureFresh($thread);
    expect($this->world->gitTokens)->toBe(2);

    $credentials->expire($thread);
    $credentials->ensureFresh($thread);
    expect($this->world->gitTokens)->toBe(3);
});

it('never mints tokens for a sandbox that is not real', function () {
    app()->instance(SandboxManager::class, new FakeSandboxManager);

    app(ThreadGitHubCredentials::class)->ensureFresh(scopedRunningThread());

    Http::assertNothingSent();
});

it('gives a private thread a token that cannot push until its owner agrees, and a new one before the push', function () {
    $jane = User::factory()->create();
    $root = scopedRunningThread(['owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Private]);
    $child = Thread::factory()->child($root)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);
    $pushes = new ArrayObject;
    // The job holds the sub-thread as it was before its sandbox woke up.
    $push = fn (): bool => ThreadPublishGuard::publish($child->refresh()->setAttribute('sandbox_state', ThreadSandboxState::Paused)->syncOriginal(), function () use ($pushes, $child): void {
        $pushes[] = $this->world->git["yak-thread-{$child->id}"];
    });

    app(ThreadGitHubCredentials::class)->ensureFresh($child);
    app(ThreadGitHubCredentials::class)->ensureFresh($child);
    expect($push())->toBeFalse()->and($pushes->getArrayCopy())->toBe([])->and($this->world->gitTokens)->toBe(1)
        ->and($this->world->asked[0]['permissions']['contents'])->toBe('read');

    ThreadPublishGuard::acknowledge($root);
    expect($push())->toBeTrue()->and($push())->toBeTrue()
        ->and($pushes->getArrayCopy())->toBe(['write-2', 'write-2']);
});

it('replaces the token of every running sandbox when the family becomes private, and when it is shared again', function () {
    Queue::fake();
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync');
    $jane = User::factory()->create();
    $root = scopedRunningThread(['owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Team]);
    $child = Thread::factory()->child($root)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'child-box']);
    $share = function (ThreadShareMode $mode) use ($root, $jane): array {
        app(ThreadSharing::class)->apply($root->refresh(), $jane, $mode);
        Queue::pushed(SyncSandboxKeysJob::class)->each(fn (SyncSandboxKeysJob $job) => app()->call([$job, 'handle']));

        return array_map(fn (string $token): string => explode('-', $token)[0], $this->world->git);
    };
    foreach ([$root, $child] as $thread) {
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);
    }

    expect($share(ThreadShareMode::OnlyMe))->toBe(['box' => 'read', 'child-box' => 'read'])
        ->and($share(ThreadShareMode::Everyone))->toBe(['box' => 'write', 'child-box' => 'write']);

    // A team thread keeps the token it has, like before.
    $minted = $this->world->gitTokens;
    $share(ThreadShareMode::Everyone);
    expect($this->world->gitTokens)->toBe($minted);
});

it('lets only a teleport of the owner make a token that pushes', function (string $who, TeleportState $state, string $access) {
    $people = ['owner' => User::factory()->create(), 'co-worker' => User::factory()->create()];
    $thread = scopedRunningThread(['owner_user_id' => $people['owner']->id, 'visibility' => ThreadVisibility::Private]);
    app(ThreadGitHubCredentials::class)->ensureFresh($thread);
    Teleport::factory()->create(['thread_id' => $thread->id, 'user_id' => $people[$who]->id, 'state' => $state]);

    app(ThreadGitHubCredentials::class)->ensureFresh($thread);

    expect($this->world->git['box'])->toStartWith("{$access}-");
})->with([
    'owner' => ['owner', TeleportState::Preparing, 'write'],
    'co-worker' => ['co-worker', TeleportState::Preparing, 'read'],
    'cancelled' => ['owner', TeleportState::Cancelled, 'read'],
]);

it('records the access it prepared for before the mint, so a repository that turns public meanwhile asks for another write', function () {
    $thread = scopedRunningThread();
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('containerName')->andReturn('box');
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command) {
        if ($command[0] === 'git') {
            Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);
        }

        return Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    $credentials = app(ThreadGitHubCredentials::class);

    $credentials->ensureFresh($thread);

    expect($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and($credentials->isCurrent($thread->fresh()))->toBeFalse();
});

it('takes the git token file out of the sandbox of a thread whose repository Yak does not know as private', function () {
    $this->world->git['box'] = 'write-0';

    app(ThreadGitHubCredentials::class)->install(scopedRunningThread(['repo' => 'acme/unknown']));

    expect($this->world->git)->toBe([]);
});
