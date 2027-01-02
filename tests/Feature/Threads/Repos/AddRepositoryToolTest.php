<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);

    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', 'branch' => 'yak/thread-branch']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app']);
});

function fakeReachableRepositories(array $reachable = ['acme/docs']): void
{
    $fakes = [
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response([
            'token' => 'ghs_scoped',
            'expires_at' => now()->addHour()->toIso8601String(),
            'repository_selection' => 'selected',
            'repositories' => [['name' => 'app'], ['name' => 'docs']],
            'permissions' => $request->data()['permissions'] ?? ['contents' => 'read', 'metadata' => 'read'],
        ], 201),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read'], ['acme/app', 'acme/docs']),
        'api.github.com/app' => Http::response(['slug' => 'yak-app']),
    ];

    foreach ($reachable as $slug) {
        $fakes["api.github.com/repos/{$slug}"] = Http::response(['description' => null, 'topics' => []]);
        $fakes["api.github.com/repos/{$slug}/installation"] = Http::response(['id' => 42]);
    }

    Http::fake([...$fakes, 'api.github.com/repos/*' => Http::response([], 404)]);
}

function addRepositoryCall(array $input): YakToolCall
{
    return new YakToolCall('call-1', 'add_repository', $input);
}

function queueSetup(string $cloneLog = '', int $cloneExit = 0): void
{
    $sandbox = app(SandboxManager::class);
    foreach (range(1, 4) as $ignored) {
        $sandbox->queueExecResult(Process::result());
    }
    $sandbox->queueExecResult(Process::result("@@YAK_BEGIN 0\n{$cloneLog}\n@@YAK_EXIT 0 {$cloneExit} 3\n"));
    $sandbox->queueExecResult(Process::result("@@YAK_INSPECT 0\n@@YAK_HEAD\nabc\n@@YAK_CONFIG\n\n@@YAK_FILES\n\n@@YAK_END\n"));
}

function repositoryCards(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'repository')->orderBy('sequence')->get()
        ->map(fn (object $row): array => json_decode($row->payload, true))->all();
}

it('adds a changes repository and returns its path', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    fakeReachableRepositories();
    queueSetup();

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'reason' => 'Needs the docs']));

    $row = $this->thread->repositories()->where('repo', 'acme/docs')->first();
    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('/home/yak/extras/docs')
        ->and($row->role)->toBe(RepositoryRole::Changes)
        ->and($row->added_by)->toBe('claude')
        ->and($row->add_reason)->toBe('Needs the docs')
        ->and($row->setup_status)->toBe(RepositorySetupStatus::Ready);
});

it('stores the Yak slug of a repository named by its GitHub name', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/Docs-Renamed']);
    fakeReachableRepositories(['acme/Docs-Renamed']);
    queueSetup();

    app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'ACME/docs-renamed', 'reason' => 'Needs the docs']));

    expect($this->thread->repositories()->pluck('repo')->all())->toBe(['acme/app', 'acme/docs']);
});

it('gives a repository with a colliding short name an owner-prefixed path', function () {
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/docs']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    Repository::factory()->create(['slug' => 'other/docs']);
    fakeReachableRepositories(['other/docs']);
    queueSetup();

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'other/docs', 'reason' => 'Needs it']));

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('/home/yak/extras/other-docs')
        ->and($this->thread->repositories()->where('repo', 'other/docs')->value('sandbox_path'))->toBe('/home/yak/extras/other-docs');
});

it('stores the context role', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    fakeReachableRepositories();
    queueSetup();

    app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'context']));

    expect($this->thread->repositories()->where('repo', 'acme/docs')->first()->role)->toBe(RepositoryRole::Context);
});

it('rejects the primary role and unknown roles', function () {
    $router = app(YakToolRouter::class);

    expect($router->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'primary']))->isError)->toBeTrue()
        ->and($router->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'bogus']))->isError)->toBeTrue()
        ->and($router->handle($this->thread, addRepositoryCall(['repo' => 'not a slug']))->isError)->toBeTrue()
        ->and($this->thread->repositories()->count())->toBe(1);
});

it('creates no row and reports no access for an unreachable repository', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    fakeReachableRepositories([]);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('Yak cannot reach acme/docs.')->toContain('Yak continues this request by itself')
        ->and($this->thread->repositories()->count())->toBe(1)
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and(repositoryCards($this->thread))->toHaveCount(1)
        ->and(repositoryCards($this->thread)[0]['state'])->toBe('no_access');
});

it('publishes a card for a repository the GitHub app can see but Yak has not connected, with the admins to ask', function () {
    $admin = User::factory()->create(['is_admin' => true, 'name' => 'Ada Admin']);
    User::factory()->create(['is_admin' => false]);
    fakeReachableRepositories(['acme/docs']);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'context']));

    $card = repositoryCards($this->thread)[0];
    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('not connected to Yak yet')
        ->and($card['cause'])->toBe('not_in_yak')
        ->and($card['github'])->toBe(['description' => null, 'isPrivate' => false, 'language' => null, 'defaultBranch' => null, 'pushedAt' => null])
        ->and($card['admins'])->toBe([['id' => $admin->id, 'name' => 'Ada Admin']])
        ->and($card['askedBy'])->toBeNull();
});

it('keeps a repository whose setup failed and tells Claude to stop and ask', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    fakeReachableRepositories();
    queueSetup('fatal: repository not found', 128);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs']));

    $row = $this->thread->repositories()->where('repo', 'acme/docs')->first();
    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('Stop and ask the person how to proceed; do not continue in that repo.')
        ->and($row->setup_status)->toBe(RepositorySetupStatus::Failed);
});

it('returns the existing path for a duplicate without recloning', function () {
    ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);
    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs']));

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('/home/yak/extras/docs')
        ->and($this->thread->repositories()->count())->toBe(2);
    Http::assertNothingSent();
    expect(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty();
});

it('gives a context repository that nobody chose as context the role changes when Claude asks for it', function (?string $addedBy) {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $row = ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs', 'added_by' => $addedBy]);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'changes']));

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('/home/yak/extras/docs now has the role changes')
        ->and($row->refresh()->role)->toBe(RepositoryRole::Changes)
        ->and($row->branch)->toBe('yak/thread-branch')
        ->and($this->thread->repositories()->count())->toBe(2);
})->with(['added by Claude' => ['claude'], 'from a teleport' => [null], 'from a research thread' => ['start']]);

it('leaves a repository that a person chose as context alone', function (array $attributes) {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $row = ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', ...$attributes]);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'changes']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('A person chose acme/docs as context')
        ->and($row->refresh()->role)->toBe(RepositoryRole::Context);
})->with([
    'picked at the start' => [['added_by' => 'start', 'is_context_by_person' => true]],
    'switched to context later' => [['added_by' => 'claude', 'is_context_by_person' => true]],
]);

it('does not send Claude to a context repository whose setup failed', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $row = ThreadRepository::factory()->context()->failed()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', 'added_by' => 'claude']);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'changes']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('its setup failed')
        ->and($row->refresh()->role)->toBe(RepositoryRole::Context);
});

it('refuses the role changes for a public repository that is in the thread as context', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    $row = ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/open', 'sandbox_path' => '/home/yak/extras/open']);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/open', 'role' => 'changes']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe(RepositoryMix::publicChanges('acme/open'))
        ->and($row->refresh()->role)->toBe(RepositoryRole::Context);
});

it('keeps a changes repository as it is when Claude asks for it as context', function () {
    $row = ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);

    $result = app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs', 'role' => 'context']));

    expect($result->isError)->toBeFalse()->and($row->refresh()->role)->toBe(RepositoryRole::Changes);
});

it('passes other tools to the inner router', function () {
    $result = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('c', 'list_threads', []));

    expect($result->isError)->toBeFalse();
});

it('mints scoped tokens that include the new repository', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    fakeReachableRepositories();
    queueSetup();

    app(YakToolRouter::class)->handle($this->thread, addRepositoryCall(['repo' => 'acme/docs']));

    $scoped = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request->data()['repositories']))
        ->map(fn (array $pair): array => $pair[0]->data()['repositories'])->first();
    expect($scoped)->toEqualCanonicalizing(['app', 'docs']);
});

it('takes no repository a thread may not work with, and looks nothing up', function (Closure $prepare, string $role, string $message) {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs', 'github_installation_id' => 7]);
    $prepare($this->thread);

    $outcome = app(AddRepository::class)->add($this->thread->refresh(), 'acme/docs', RepositoryRole::from($role), '');

    expect($outcome->status)->toBe('invalid')
        ->and($outcome->message)->toContain($message)
        ->and($this->thread->repositories()->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'a thread with public repository limits' => [function (Thread $thread): void {
        DB::table('threads')->where('id', $thread->id)->update(['has_public_repo_limits' => true]);
    }, 'context', RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS],
    'an idea that would change it' => [function (Thread $thread): void {
        DB::table('threads')->where('id', $thread->id)->update(['is_idea' => true]);
    }, 'changes', 'An idea only reads repositories.'],
    'another GitHub account' => [function (Thread $thread): void {}, 'context', 'belongs to another GitHub account'],
]);
