<?php

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\PublicRepos\RepositoryReach;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
});

/**
 * GitHub for one installation of the account `acme`. A token request is answered with exactly the repositories it names.
 *
 * @param  array<string, bool>  $installed  full name to whether the repository is private
 */
function reachGitHub(array $installed): void
{
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(isset($request['repositories']) ? [
            'token' => 'ghs_' . count($request['repositories']),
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
    $sandbox->create($thread);
    $sandbox->start($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    foreach ($contextSlugs as $slug) {
        ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => $slug]);
    }

    return $thread;
}

it('gives a limited thread tokens for its own repo only', function () {
    reachGitHub(['acme/widgets' => false, 'acme/secret' => true]);
    reachRepository('widgets', 'public');
    reachRepository('secret');
    $thread = reachThread(['repo' => 'acme/widgets', 'has_public_repo_limits' => true]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(reachedRepositories())->toBe([['widgets'], ['widgets']]);
});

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
    $installed = [];

    foreach (range(1, 600) as $number) {
        $installed["acme/repo-{$number}"] = true;
    }

    reachGitHub($installed);
    reachRepository('app');

    expect(app(RepositoryReach::class)->nonPublicNames())->toBe(['app']);

    foreach (range(1, 600) as $number) {
        Repository::factory()->create(['slug' => "acme/repo-{$number}", 'github_full_name' => "acme/repo-{$number}"]);
    }

    expect(app(RepositoryReach::class)->nonPublicNames())->toHaveCount(500);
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

it('gives setup, review and preview of a public repo a token for that repo only', function () {
    reachGitHub(['acme/app' => true, 'acme/open' => false]);
    reachRepository('app');
    $open = reachRepository('open', 'public');
    Process::fake();

    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', $open);

    expect(reachedRepositories())->toBe([['open'], ['open']]);
});

it('gives a sandbox of a private repo a git token for that repo and a gh token for all non-public repos', function () {
    reachGitHub(['acme/app' => true, 'acme/lib' => true, 'acme/open' => false]);
    $app = reachRepository('app');
    reachRepository('lib');
    reachRepository('open', 'public');
    Process::fake();

    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', $app);

    expect(reachedRepositories()[0])->toBe(['app'])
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

it('refuses to mint an agent token without a repository name', function () {
    Http::fake(['api.github.com/app/installations/42' => Http::response(['permissions' => ['contents' => 'read']])]);

    expect(fn () => app(AppService::class)->getAgentInstallationToken(42, []))->toThrow(RuntimeException::class);
    expect(reachedRepositories())->toBe([]);
});
