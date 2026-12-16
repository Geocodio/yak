<?php

use App\Channels\GitHub\AppService;
use App\Enums\TeleportState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\GitHubInstallationToken;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);
    foreach (['acme/app', 'acme/lib', 'acme/docs'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    }
    GitHubInstallationToken::factory()->create(['installation_id' => 42, 'token' => 'ghs_installation', 'expires_at' => now()->addHour()]);
});

function fakeTokenEndpoint(array $body, int $status = 201): void
{
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response($body, $status),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']),
    ]);
}

function scopedBody(array $overrides = []): array
{
    return [
        'token' => 'ghs_scoped',
        'repository_selection' => 'selected',
        'repositories' => [['name' => 'app'], ['name' => 'lib']],
        'permissions' => ['contents' => 'write', 'metadata' => 'read'],
        ...$overrides,
    ];
}

function tokenRequests(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens'))->map(fn (array $pair): Request => $pair[0])->values()->all();
}

it('requests a token limited to the thread repositories and contents write', function () {
    fakeTokenEndpoint(scopedBody());

    $token = app(AppService::class)->getScopedInstallationToken(42, ['app', 'lib'], ['contents' => 'write', 'metadata' => 'read']);

    expect($token)->toBe('ghs_scoped');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens')
        && $request['repositories'] === ['app', 'lib']
        && $request['permissions'] === ['contents' => 'write', 'metadata' => 'read']);
});

it('throws when the response covers a repository that was not requested', function () {
    fakeTokenEndpoint(scopedBody(['repositories' => [['name' => 'app'], ['name' => 'secrets']]]));

    app(AppService::class)->getScopedInstallationToken(42, ['app'], ['contents' => 'write']);
})->throws(RuntimeException::class, 'not limited to the requested repositories');

it('throws when the response is installation wide', function () {
    fakeTokenEndpoint(scopedBody(['repository_selection' => 'all', 'repositories' => []]));

    app(AppService::class)->getScopedInstallationToken(42, ['app'], ['contents' => 'write']);
})->throws(RuntimeException::class, 'not limited to the requested repositories');

it('throws when the response grants wider permissions than requested', function () {
    fakeTokenEndpoint(scopedBody(['repositories' => [['name' => 'app']], 'permissions' => ['contents' => 'write', 'administration' => 'write']]));

    app(AppService::class)->getScopedInstallationToken(42, ['app'], ['contents' => 'write']);
})->throws(RuntimeException::class, 'wider permissions');

it('refuses an empty repository list without calling GitHub', function () {
    Http::fake();

    expect(fn () => app(AppService::class)->getScopedInstallationToken(42, [], ['contents' => 'write']))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('puts both tokens on the sandbox through stdin, context repos included', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib']);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::sequence()
            ->push(scopedBody(['token' => 'ghs_git']))
            ->push(scopedBody(['token' => 'ghs_gh', 'permissions' => ['contents' => 'read', 'metadata' => 'read']])),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'pull_requests' => 'write']),
    ]);

    app(ThreadGitHubCredentials::class)->install($thread);

    $requests = tokenRequests();
    expect($requests)->toHaveCount(2)
        ->and($requests[0]['repositories'])->toEqualCanonicalizing(['app', 'lib'])
        ->and($requests[0]['permissions'])->toBe(['contents' => 'write', 'metadata' => 'read'])
        ->and($requests[1]['repositories'])->toEqualCanonicalizing(['app', 'lib', 'docs'])
        ->and($requests[1]['permissions'])->toBe(['contents' => 'read', 'metadata' => 'read', 'pull_requests' => 'write']);

    $execs = collect($sandbox->calls)->where('operation', 'exec');
    expect($execs->pluck('arguments.stdin')->filter()->values()->all())->toBe(['ghs_git', 'ghs_gh']);
    $execs->each(fn (array $call) => expect(implode(' ', $call['arguments']['command']))->not->toContain('ghs_'));
});

it('adds workflows write to the git token once the installation has accepted it', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandbox->create($thread);
    $sandbox->start($thread);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::sequence()
            ->push(scopedBody(['token' => 'ghs_git', 'repositories' => [['name' => 'app']], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write']]))
            ->push(scopedBody(['token' => 'ghs_gh', 'repositories' => [['name' => 'app']], 'permissions' => ['contents' => 'read', 'metadata' => 'read']])),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write']),
    ]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(tokenRequests()[0]['permissions'])->toBe(['contents' => 'write', 'metadata' => 'read', 'workflows' => 'write'])
        ->and(tokenRequests()[1]['permissions'])->not->toHaveKey('workflows');
});

it('mints new tokens on the next push once expired', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class);
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([['full_name' => 'acme/app', 'private' => true]]);
    $github->shouldReceive('installationPermissions')->twice()->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')->twice()->andReturn('ghs_write');
    $github->shouldReceive('getAgentInstallationToken')->twice()->andReturn('ghs_agent');
    $credentials = new ThreadGitHubCredentials($github, $sandboxes);

    $credentials->ensureFresh($thread);
    $credentials->expire($thread);
    $credentials->ensureFresh($thread);
});

it('takes the git login back after `gh auth setup-git` replaced it with two entries', function () {
    $config = tempnam(sys_get_temp_dir(), 'yak-gitconfig-');
    file_put_contents($config, "[credential \"https://github.com\"]\n\thelper = \n\thelper = !/usr/bin/gh auth git-credential\n");
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class);
    $sandboxes->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command) => $command[0] === 'git'
        ? Process::env(['GIT_CONFIG_GLOBAL' => $config])->run($command)
        : Process::result());
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('installationPermissions')->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')->andReturn('ghs_write');
    $github->shouldReceive('getAgentInstallationToken')->andReturn('ghs_agent');

    (new ThreadGitHubCredentials($github, $sandboxes))->install($thread);

    $helpers = Process::run(['git', 'config', '--file', $config, '--get-all', 'credential.https://github.com.helper'])->output();
    unlink($config);

    expect(explode("\n", trim($helpers)))->toHaveCount(1)->and($helpers)->toContain('git-token')->not->toContain('gh auth');
});

it('fails closed instead of minting a wide token when GitHub widens the scope', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    fakeTokenEndpoint(scopedBody(['repository_selection' => 'all']));

    expect(fn () => app(ThreadGitHubCredentials::class)->install($thread))->toThrow(RuntimeException::class);
    expect(collect($sandbox->calls)->where('operation', 'exec'))->toBeEmpty();
});

it('does nothing without a configured installation', function () {
    config()->set('yak.channels.github.installation_id', 0);
    Http::fake();

    app(ThreadGitHubCredentials::class)->install(Thread::factory()->create());

    Http::assertNothingSent();
});

it('replaces sandbox tokens only once they may have expired', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class);
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([['full_name' => 'acme/app', 'private' => true]]);
    $github->shouldReceive('installationPermissions')->twice()->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')->twice()->andReturn('ghs_write');
    $github->shouldReceive('getAgentInstallationToken')->twice()->andReturn('ghs_agent');
    $credentials = new ThreadGitHubCredentials($github, $sandboxes);

    $credentials->ensureFresh($thread);
    $credentials->ensureFresh($thread);
    $this->travel(46)->minutes();
    $credentials->ensureFresh($thread);
});

it('never mints tokens for a sandbox that is not real', function () {
    $github = Mockery::mock(AppService::class);
    $github->shouldNotReceive('getScopedInstallationToken');

    (new ThreadGitHubCredentials($github, new FakeSandboxManager))->ensureFresh(Thread::factory()->create());
});

it('mints the gh token for every non-public repository the installation sees', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandbox->create($thread);
    $sandbox->start($thread);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::sequence()
            ->push(scopedBody(['token' => 'ghs_git', 'repositories' => [['name' => 'app']]]))
            ->push(scopedBody(['token' => 'ghs_gh', 'repositories' => [['name' => 'app'], ['name' => 'lib'], ['name' => 'docs']], 'permissions' => ['contents' => 'read', 'metadata' => 'read', 'issues' => 'write']])),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']),
    ]);

    app(ThreadGitHubCredentials::class)->install($thread);

    $requests = tokenRequests();
    expect($requests[0]['repositories'])->toBe(['app'])
        ->and($requests[1]['repositories'])->toEqualCanonicalizing(['app', 'lib', 'docs'])
        ->and($requests[1]['permissions'])->toBe(['contents' => 'read', 'issues' => 'write', 'metadata' => 'read']);
});

/**
 * A real sandbox manager and GitHub, seen from the outside: what each new git token may do, and each push, in order.
 *
 * @return ArrayObject<int, string>
 */
function gitTokenLog(): ArrayObject
{
    $log = new ArrayObject;
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    app()->instance(SandboxManager::class, $sandboxes);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([['full_name' => 'acme/app', 'private' => true]]);
    $github->shouldReceive('installationPermissions')->andReturn(['workflows' => 'write']);
    $github->shouldReceive('getScopedInstallationToken')->andReturnUsing(function (int $installation, array $names, array $permissions) use ($log): string {
        $log[] = "contents {$permissions['contents']}" . (isset($permissions['workflows']) ? ', workflows ' . $permissions['workflows'] : '');

        return 'ghs_git';
    });
    $github->shouldReceive('getAgentInstallationToken')->andReturn('ghs_agent');
    $github->shouldReceive('revokeInstallationToken')->with('ghs_git');
    app()->instance(AppService::class, $github);

    return $log;
}

it('gives a private thread a token that cannot push until its owner agrees, and a new one before the push', function () {
    $log = gitTokenLog();
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $root = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Private, 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($root)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);
    // The job holds the sub-thread as it was before its sandbox woke up.
    $push = fn (Thread $thread): bool => ThreadPublishGuard::publish($thread->refresh()->setAttribute('sandbox_state', ThreadSandboxState::Paused)->syncOriginal(), function () use ($log): void {
        $log[] = 'push';
    });

    app(ThreadGitHubCredentials::class)->ensureFresh($child);
    app(ThreadGitHubCredentials::class)->ensureFresh($child);
    expect($push($child))->toBeFalse()->and($log->getArrayCopy())->toBe(['contents read']);

    ThreadPublishGuard::acknowledge($root);
    expect($push($child))->toBeTrue()->and($push($child))->toBeTrue()
        ->and($log->getArrayCopy())->toBe(['contents read', 'contents write, workflows write', 'push', 'push']);
});

it('replaces the token of every running sandbox when the family becomes private, and when it is shared again', function () {
    $log = gitTokenLog();
    Queue::fake();
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync');
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $root = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Team, 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($root)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);
    $share = function (ThreadShareMode $mode) use ($root, $jane, $log): array {
        $log->exchangeArray([]);
        app(ThreadSharing::class)->apply($root->refresh(), $jane, $mode);
        Queue::pushed(SyncSandboxKeysJob::class)->each(fn (SyncSandboxKeysJob $job) => app()->call([$job, 'handle']));

        return $log->getArrayCopy();
    };
    collect([$root, $child])->each(fn (Thread $thread) => app(ThreadGitHubCredentials::class)->ensureFresh($thread));
    expect($log->getArrayCopy())->toBe(array_fill(0, 2, 'contents write, workflows write'));

    expect($share(ThreadShareMode::OnlyMe))->toBe(['contents read', 'contents read'])
        ->and($share(ThreadShareMode::Everyone))->toBe(array_fill(0, 2, 'contents write, workflows write'))
        // A team thread keeps the token it has, like before.
        ->and($share(ThreadShareMode::Everyone))->toBe([]);
});

it('lets only a teleport of the owner make a token that pushes', function (string $who, TeleportState $state, string $access) {
    $log = gitTokenLog();
    $people = ['owner' => User::factory()->create(['name' => 'Jane Cooper']), 'co-worker' => User::factory()->create(['name' => 'Priya Shah'])];
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $people['owner']->id, 'visibility' => ThreadVisibility::Private, 'sandbox_state' => ThreadSandboxState::Running]);
    app(ThreadGitHubCredentials::class)->ensureFresh($thread);
    Teleport::factory()->create(['thread_id' => $thread->id, 'user_id' => $people[$who]->id, 'state' => $state]);

    app(ThreadGitHubCredentials::class)->ensureFresh($thread);

    expect($log->getArrayCopy())->toBe(array_values(array_unique(['contents read', $access])));
})->with([
    'owner' => ['owner', TeleportState::Preparing, 'contents write, workflows write'],
    'co-worker' => ['co-worker', TeleportState::Preparing, 'contents read'],
    'cancelled' => ['owner', TeleportState::Cancelled, 'contents read'],
]);

it('records the access it prepared for as read before the mint, so rights lost during the mint ask for another write', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class);
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([['full_name' => 'acme/app', 'private' => true]]);
    $github->shouldReceive('installationPermissions')->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')->andReturnUsing(function () {
        Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);

        return 'ghs_write';
    });
    $github->shouldReceive('getAgentInstallationToken')->andReturn('ghs_agent');
    $credentials = new ThreadGitHubCredentials($github, $sandboxes);

    $credentials->ensureFresh($thread);

    expect($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and($credentials->isCurrent($thread->fresh()))->toBeFalse();
});
