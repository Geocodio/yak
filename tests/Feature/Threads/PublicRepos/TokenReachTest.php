<?php

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Events\RepositoryBecamePublic;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SetupYakJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\PublicRepos\RenewTokensOfPrivateThreads;
use App\Services\Threads\PublicRepos\RepositoryReach;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
});

/**
 * GitHub for one installation of the account `acme`. A token request is answered with exactly the repositories it names.
 *
 * @param  array<string, bool>  $installed  full name to whether the repository is private
 */
function reachGitHub(array $installed, ?Closure $onRevoke = null): void
{
    $minted = (object) ['count' => 0];
    Http::fake([
        'api.github.com/installation/token' => fn (Request $request) => Http::response('', $onRevoke ? $onRevoke(str_replace('Bearer ', '', $request->header('Authorization')[0])) : 204),
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(isset($request['repositories']) ? [
            'token' => 'ghs_' . ++$minted->count,
            'repository_selection' => 'selected',
            'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']),
            'permissions' => $request['permissions'],
        ] : ['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/app/installations/42' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']]),
        'api.github.com/installation/repositories*' => Http::response([
            'total_count' => count($installed),
            'repositories' => array_map(fn (string $fullName, bool $isPrivate): array => [
                'id' => crc32($fullName), 'full_name' => $fullName, 'name' => explode('/', $fullName)[1], 'default_branch' => 'main',
                'clone_url' => "https://github.com/{$fullName}.git", 'private' => $isPrivate,
            ], array_keys($installed), array_values($installed)),
        ]),
    ]);
}

/** @return list<list<string>> the repositories named by each token request, in order */
function reachedRepositories(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request['repositories']))
        ->map(fn (array $pair): array => $pair[0]['repositories'])->values()->all();
}

function reachRepository(string $name, string $state = 'private'): Repository
{
    $factory = Repository::factory()->state(['slug' => "acme/{$name}", 'github_full_name' => "acme/{$name}"]);

    return match ($state) {
        'public' => $factory->public()->create(),
        'unknown' => $factory->unknownVisibility()->create(),
        default => $factory->create(),
    };
}

function reachThread(array $attributes, string ...$contextSlugs): Thread
{
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create($attributes);

    if (! isset($attributes['sandbox_state'])) {
        $sandbox->create($thread);
        $sandbox->start($thread);
    }

    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    foreach ($contextSlugs as $slug) {
        ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => $slug]);
    }

    return $thread;
}

it('never names a public repo in a token of a private session', function () {
    reachGitHub(['acme/app' => true, 'acme/other' => true, 'acme/open' => false]);
    reachRepository('app');
    reachRepository('other');
    reachRepository('open', 'public');
    $thread = reachThread(['repo' => 'acme/app'], 'acme/open');

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(reachedRepositories())->toHaveCount(2)
        ->and(reachedRepositories()[0])->toBe(['app'])
        ->and(reachedRepositories()[1])->toEqualCanonicalizing(['app', 'other']);
});

it('writes no token and removes the token files when a private session has only public repos', function () {
    reachGitHub(['acme/open' => false]);
    $open = reachRepository('open');
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/open']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open']);
    $open->update(['github_visibility' => GitHubVisibility::Public]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(reachedRepositories())->toBe([])
        ->and(collect($sandbox->calls)->where('operation', 'exec')->pluck('arguments.command')->map(fn (array $command): string => implode(' ', $command))->unique()->values()->all())->toContain('rm -f /home/yak/.config/yak/git-token', 'rm -f /home/yak/.config/yak/gh-token');
});

it('gives a limited thread tokens for its primary repo only, whatever other repos it lists', function () {
    reachGitHub(['acme/widgets' => false, 'acme/secret' => true]);
    reachRepository('widgets', 'public');
    reachRepository('secret');
    $thread = reachThread(['repo' => 'acme/widgets'], 'acme/secret');
    expect($thread->hasPublicRepoLimits())->toBeTrue();

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(reachedRepositories())->toBe([['widgets'], ['widgets']]);
});

it('gives a thread that lost its private access no gh token, also when it has a private extra repo', function () {
    reachGitHub(['acme/app' => true, 'acme/lib' => true]);
    $app = reachRepository('app');
    reachRepository('lib');
    $thread = reachThread(['repo' => 'acme/app'], 'acme/lib');
    $app->update(['github_visibility' => GitHubVisibility::Public]);

    app(ThreadGitHubCredentials::class)->install($thread);

    // Only a git token that reads is left.
    expect(reachedRepositories())->toBe([['lib']])
        ->and(Http::recorded(fn (Request $request): bool => isset($request['repositories']))->sole()[0]['permissions'])->toBe(['contents' => 'read', 'metadata' => 'read']);
});

it('leaves a repo without a Yak row out of the git token', function () {
    reachGitHub(['acme/app' => true, 'acme/ghost' => true]);
    reachRepository('app');
    $thread = reachThread(['repo' => 'acme/app'], 'acme/ghost');

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(reachedRepositories()[0])->toBe(['app']);
});

it('names a repo of the installation account only', function () {
    reachGitHub(['acme/app' => true, 'ACME/Mixed' => true, 'elsewhere/app' => true]);
    reachRepository('app');
    Repository::factory()->create(['slug' => 'elsewhere/app', 'github_full_name' => 'elsewhere/app']);

    expect(app(RepositoryReach::class)->nonPublicNames())->toEqualCanonicalizing(['app', 'Mixed'])
        ->and(app(RepositoryReach::class)->ownNames(['elsewhere/app', 'Acme/app']))->toBe(['app']);
});

it('leaves out a repo that turned public after the list was cached, whatever the case of its name', function () {
    reachGitHub(['acme/app' => true, 'acme/Fresh' => true]);
    $fresh = reachRepository('Fresh');
    expect(app(RepositoryReach::class)->nonPublicNames())->toEqualCanonicalizing(['app', 'Fresh']);

    $fresh->update(['github_full_name' => 'ACME/fresh', 'github_visibility' => GitHubVisibility::Public]);

    expect(app(RepositoryReach::class)->nonPublicNames())->toBe(['app']);
    Http::assertSentCount(3);
});

it('leaves out a repo that Yak does not know to be private', function () {
    reachGitHub(['acme/app' => true, 'acme/unsure' => true]);
    reachRepository('unsure', 'unknown');

    expect(app(RepositoryReach::class)->nonPublicNames())->toBe(['app']);
});

it('falls back to the private repos registered in Yak when GitHub cannot list the installation', function () {
    Http::fake([
        'api.github.com/installation/repositories*' => Http::response('', 503),
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/app/installations/42' => Http::response(['account' => ['login' => 'acme']]),
    ]);
    reachRepository('app');
    reachRepository('open', 'public');

    expect(app(RepositoryReach::class)->nonPublicNames())->toBe(['app']);
});

it('asks for at most 500 repos', function () {
    $listed = array_fill_keys(array_map(fn (int $number): string => "acme/repo-{$number}", range(1, 501)), true);
    reachGitHub($listed);
    $app = reachRepository('app');
    reachRepository('open', 'public');
    $reach = app(RepositoryReach::class);

    // More than a token takes: the repos registered in Yak stand in.
    expect($reach->nonPublicNames())->toBe(['app']);

    $row = Arr::except($app->getAttributes(), ['id']);
    Repository::query()->insert(array_map(fn (string $fullName): array => [...$row, 'slug' => $fullName, 'github_full_name' => $fullName], array_keys($listed)));

    expect($reach->nonPublicNames())->toHaveCount(500);
});

it('gives a public repo its own name and a private one every non-public repo', function () {
    reachGitHub(['acme/app' => true, 'acme/lib' => true, 'acme/open' => false]);
    reachRepository('app');
    reachRepository('lib');
    $open = reachRepository('open', 'public');
    $reach = app(RepositoryReach::class);

    expect($reach->namesFor($open))->toBe(['open'])
        ->and($reach->namesFor(Repository::where('slug', 'acme/app')->first()))->toEqualCanonicalizing(['app', 'lib']);
});

it('gives setup, review and preview of a public repo tokens for that repo only, through their own caller', function (Closure $run) {
    reachGitHub(['acme/app' => true, 'acme/open' => false]);
    reachRepository('app');
    $open = reachRepository('open', 'public');
    Process::fake();

    try {
        $run(app(IncusSandboxManager::class), $open);
    } catch (Throwable) {
        // The caller fails somewhere after the credentials; only the tokens matter here.
    }

    expect(reachedRepositories())->toBe([['open'], ['open']]);
})->with([
    'setup' => [function (IncusSandboxManager $sandbox, Repository $repository): void {
        $task = YakTask::factory()->create(['repo' => $repository->slug, 'mode' => TaskMode::Setup]);
        (new ReflectionMethod(SetupYakJob::class, 'cloneRepoInSandbox'))->invoke(new SetupYakJob($task), $sandbox, 'yak-task-1', $repository);
    }],
    'review' => [function (IncusSandboxManager $sandbox, Repository $repository): void {
        $task = YakTask::factory()->create(['repo' => $repository->slug]);
        (new ReflectionMethod(RunYakReviewJob::class, 'checkoutPrHead'))->invoke(new RunYakReviewJob($task), $sandbox, 'yak-task-1', $repository, ['pr_number' => 7, 'head_sha' => str_repeat('a', 40)]);
    }],
    'preview' => [function (IncusSandboxManager $sandbox, Repository $repository): void {
        $deployment = BranchDeployment::factory()->for($repository)->create(['container_name' => 'deploy-1']);
        app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'sha123');
    }],
]);

it('gives a sandbox of a private repo git and gh tokens for all non-public repos', function () {
    reachGitHub(['acme/app' => true, 'acme/lib' => true, 'acme/open' => false]);
    $app = reachRepository('app');
    reachRepository('lib');
    reachRepository('open', 'public');
    Process::fake();

    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', $app);

    expect(reachedRepositories()[0])->toEqualCanonicalizing(['app', 'lib'])
        ->and(reachedRepositories()[1])->toEqualCanonicalizing(['app', 'lib']);
});

it('writes no token for a repo of another account', function () {
    reachGitHub(['acme/app' => true]);
    $elsewhere = Repository::factory()->public()->create(['slug' => 'elsewhere/open', 'github_full_name' => 'elsewhere/open']);
    Process::fake();

    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', $elsewhere);

    expect(reachedRepositories())->toBe([]);
    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'rm -f /home/yak/.config/yak/gh-token'));
});

it('refuses a token that reaches more than was asked', function () {
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_wide', 'repository_selection' => 'selected', 'repositories' => [['name' => 'app'], ['name' => 'secret']], 'permissions' => ['contents' => 'read']], 201),
        'api.github.com/app/installations/42' => Http::response(['permissions' => ['contents' => 'read']]),
    ]);

    app(AppService::class)->getAgentInstallationToken(42, ['app']);
})->throws(RuntimeException::class, 'not limited to the requested repositories');

it('refuses to mint an agent token when the installation grants no agent permission', function () {
    Http::fake(['api.github.com/app/installations/42' => Http::response(['permissions' => ['workflows' => 'write']])]);

    expect(fn () => app(AppService::class)->getAgentInstallationToken(42, ['app']))->toThrow(RuntimeException::class, 'grants none of the agent permissions');
    expect(reachedRepositories())->toBe([]);
});

it('refuses to mint an agent token without a repository name', function () {
    Http::fake(['api.github.com/app/installations/42' => Http::response(['permissions' => ['contents' => 'read']])]);

    expect(fn () => app(AppService::class)->getAgentInstallationToken(42, []))->toThrow(RuntimeException::class);
    expect(reachedRepositories())->toBe([]);
});

it('removes the old gh token file when the new gh token cannot be minted', function () {
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => isset($request['permissions']['issues'])
            ? Http::response('', 500)
            : Http::response(['token' => 'ghs_x', 'repository_selection' => 'selected', 'repositories' => [['name' => 'app']], 'permissions' => $request['permissions']], 201),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write'], ['acme/app']),
    ]);
    $app = reachRepository('app');
    Process::fake();

    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', $app);

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'rm -f /home/yak/.config/yak/gh-token'));
});

it('throws on a failed page of the repository list, so no partial list is used', function () {
    Http::fake([
        'api.github.com/installation/repositories*' => Http::response('', 502),
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201),
    ]);

    app(AppService::class)->listInstallationRepositories(42);
})->throws(RequestException::class);

it('never caches an empty account login', function () {
    Http::fake([
        'api.github.com/app/installations/42' => Http::sequence()->push(['permissions' => []])->push(['account' => ['login' => 'acme'], 'permissions' => []]),
    ]);
    $reach = app(RepositoryReach::class);

    expect(fn () => $reach->ownNames(['acme/app']))->toThrow(RuntimeException::class)
        ->and($reach->ownNames(['acme/app']))->toBe(['app']);
});

/**
 * A running thread, a sleeping thread and a limited thread, each with tokens (running: ghs_1, ghs_2; sleeping: ghs_3,
 * ghs_4; limited: ghs_5, ghs_6), and the repo `open` that the first two name and that has turned public since.
 *
 * @return array{0: Thread, 1: Thread, 2: Thread, 3: Repository}
 */
function reachThreadsWithTokens(?Closure $onRevoke = null): array
{
    reachGitHub(['acme/app' => true, 'acme/open' => true, 'acme/old' => false], $onRevoke);
    reachRepository('app');
    $open = reachRepository('open');
    reachRepository('old', 'public');
    $running = reachThread(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);
    $sleeping = reachThread(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);
    $limited = reachThread(['repo' => 'acme/old', 'sandbox_state' => ThreadSandboxState::Running]);

    foreach ([$running, $sleeping, $limited] as $thread) {
        app(ThreadGitHubCredentials::class)->install($thread);
    }

    $sleeping->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $open->update(['github_visibility' => GitHubVisibility::Public]);

    return [$running, $sleeping, $limited, $open];
}

/** @return list<string> tokens that GitHub ended */
function reachRevokedTokens(): array
{
    return Http::recorded(fn (Request $request, $response): bool => $request->method() === 'DELETE' && $response->status() === 204)
        ->map(fn (array $pair): string => str_replace('Bearer ', '', $pair[0]->header('Authorization')[0]))->values()->all();
}

it('takes a repo that became public out of the tokens of other private threads', function () {
    [, $sleeping, , $open] = reachThreadsWithTokens();
    expect(reachedRepositories()[1])->toEqualCanonicalizing(['app', 'open']);

    app(RenewTokensOfPrivateThreads::class)->handle(new RepositoryBecamePublic($open));

    expect(reachRevokedTokens())->toEqualCanonicalizing(['ghs_1', 'ghs_2', 'ghs_3', 'ghs_4'])
        ->and(array_slice(reachedRepositories(), 6))->toBe([['app'], ['app']]);

    // A sandbox that slept mints again when it wakes, without the repo.
    $sleeping->update(['sandbox_state' => ThreadSandboxState::Running]);
    // Only a real sandbox is renewed; the fake one never is.
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    app()->instance(SandboxManager::class, $sandboxes);
    app(ThreadGitHubCredentials::class)->ensureFresh($sleeping);

    expect(array_slice(reachedRepositories(), 8))->toBe([['app'], ['app']]);
});

it('finishes the other threads when one fails, and the retry finishes that one', function () {
    $failing = 'ghs_1';
    [, , , $open] = reachThreadsWithTokens(function (string $token) use (&$failing): int {
        return $token === $failing ? 500 : 204;
    });
    $listener = app(RenewTokensOfPrivateThreads::class);

    expect(fn () => $listener->handle(new RepositoryBecamePublic($open)))->toThrow(RuntimeException::class)
        ->and(reachRevokedTokens())->toContain('ghs_3', 'ghs_4')->not->toContain('ghs_1');

    $failing = '';
    $listener->handle(new RepositoryBecamePublic($open));

    expect(reachRevokedTokens())->toContain('ghs_1', 'ghs_2', 'ghs_3', 'ghs_4')->not->toContain('ghs_5')->not->toContain('ghs_6');
});

it('leaves a limited thread and the threads of the repo itself alone', function () {
    [, , , $open] = reachThreadsWithTokens();
    $open->update(['github_visibility' => GitHubVisibility::Private]);
    $own = reachThread(['repo' => 'acme/open', 'sandbox_state' => ThreadSandboxState::Running]);
    app(ThreadGitHubCredentials::class)->install($own);
    $open->update(['github_visibility' => GitHubVisibility::Public]);

    app(RenewTokensOfPrivateThreads::class)->handle(new RepositoryBecamePublic($open));

    // ghs_7 and ghs_8 are the tokens of the thread of the repo itself, which another listener stops.
    expect(reachRevokedTokens())->toContain('ghs_1')->not->toContain('ghs_5')->not->toContain('ghs_6')->not->toContain('ghs_7')->not->toContain('ghs_8')
        ->and(app(ThreadGitHubCredentials::class)->holdsTokensToTakeBack($own))->toBeTrue();
});

it('gives a limited sub-thread in another repo than its parent no token at all', function () {
    reachGitHub(['acme/widgets' => false, 'acme/secret' => true]);
    reachRepository('widgets', 'public');
    reachRepository('secret');
    $parent = reachThread(['repo' => 'acme/widgets']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/secret']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/secret']);
    app(SandboxManager::class)->create($child);
    app(SandboxManager::class)->start($child);
    expect($child->hasPublicRepoLimits())->toBeTrue();

    app(ThreadGitHubCredentials::class)->install($child);

    $removed = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->pluck('arguments.command')->map(fn (array $command): string => implode(' ', $command));
    expect(reachedRepositories())->toBe([])
        ->and($removed)->toContain('rm -f /home/yak/.config/yak/git-token', 'rm -f /home/yak/.config/yak/gh-token');
});

it('gives a repaired login the reach of its thread and never every repo', function (bool $isLimited, array $expected) {
    reachGitHub(['acme/widgets' => false, 'acme/secret' => true, 'acme/other' => true]);
    reachRepository('widgets', $isLimited ? 'public' : 'private');
    reachRepository('secret');
    reachRepository('other');
    $thread = reachThread($isLimited ? ['repo' => 'acme/widgets', 'has_public_repo_limits' => true] : ['repo' => 'acme/secret']);
    $credentials = app(ThreadGitHubCredentials::class);

    $credentials->install($thread);
    $credentials->expire($thread);
    $credentials->refresh($thread);

    expect(reachedRepositories())->toBe([...$expected, ...$expected]);
})->with([
    'limited thread' => [true, [['widgets'], ['widgets']]],
    'private thread' => [false, [['secret'], ['secret', 'other']]],
]);

it('lets the gh token of a private session read only what everyone who sees the thread can open', function () {
    reachGitHub(['acme/app' => true, 'acme/shared' => true, 'acme/secret' => true, 'acme/ghost' => true]);
    askGitHubWhoOpensRepositories();
    [$jane, $priya] = [User::factory()->withGitHub(101, 'jane')->create(), User::factory()->withGitHub(102, 'priya')->create()];
    letOpen(reachRepository('app'), RepositoryPermission::Write, $jane, $priya);
    letOpen(reachRepository('shared'), RepositoryPermission::Read, $jane, $priya);
    letOpen(reachRepository('secret'), RepositoryPermission::Write, $jane);
    $thread = reachThread(['repo' => 'acme/app', 'owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Team]);

    app(ThreadGitHubCredentials::class)->install($thread);
    expect(reachedRepositories()[1])->toEqualCanonicalizing(['app', 'shared']);

    // Only its owner sees it now, so it may read what the owner can open. A repository that is not on Yak stays out.
    $thread->update(['visibility' => ThreadVisibility::Private]);
    app(ThreadGitHubCredentials::class)->install($thread);
    expect(reachedRepositories()[3])->toEqualCanonicalizing(['app', 'shared', 'secret']);
});
