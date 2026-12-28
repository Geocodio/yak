<?php

use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    Http::fake([
        'api.github.com/installation/token' => Http::response('', 204),
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(isset($request['repositories']) ? [
            'token' => 'ghs_token', 'repository_selection' => 'selected',
            'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $request['permissions'],
        ] : ['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/app/installations/42' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write', 'workflows' => 'write']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repositories' => [
            ['id' => 1, 'full_name' => 'acme/app', 'name' => 'app', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/app.git', 'private' => true],
            ['id' => 2, 'full_name' => 'acme/open', 'name' => 'open', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/open.git', 'private' => false],
        ]]),
    ]);
    Process::fake();
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
});

/** @return list<array<string, string>> the permissions of each token request that names repositories, in order */
function mintedPermissions(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request['repositories']))
        ->map(fn (array $pair): array => $pair[0]['permissions'])->values()->all();
}

it('asks for workflows write in the git token of a limited thread', function (): void {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'has_public_repo_limits' => true]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(mintedPermissions()[0])->toBe(['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write']);
});

it('gives a container of a public repo workflows write only when it pushes', function (bool $needsWrite, array $permissions): void {
    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', Repository::where('slug', 'acme/open')->first(), $needsWrite);

    expect(mintedPermissions()[0])->toBe($permissions);
})->with([
    'no push' => [false, ['contents' => 'read', 'metadata' => 'read']],
    'push' => [true, ['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write']],
]);

it('lets the container of a private repo write only when it pushes', function (bool $needsWrite, array $permissions): void {
    app(IncusSandboxManager::class)->injectGitCredentials('yak-task-1', Repository::where('slug', 'acme/app')->first(), $needsWrite);

    expect(mintedPermissions()[0])->toBe($permissions);
})->with([
    'a turn that pushes' => [true, ['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write']],
    'setup, a review or a preview' => [false, ['contents' => 'read', 'metadata' => 'read']],
]);

it('gives a sandbox on a runner a gh token that only reads', function (string $container, string $issues): void {
    app(IncusSandboxManager::class)->injectGitCredentials($container, Repository::where('slug', 'acme/app')->first(), needsWrite: false);

    expect(mintedPermissions()[1]['issues'])->toBe($issues);
})->with([
    'the main server' => ['yak-task-1', 'write'],
    'a runner' => ['runner-1:yak-task-1', 'read'],
]);
