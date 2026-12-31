<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadKind;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\TeleportError;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Stacks\StackRules;
use App\Services\Teleport\TeleportThreadCreator;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ExistingWork\OpenWorkList;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\PublicRepos\RepositoryReach;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * The app is installed on the company (99999) and on the person's own account (7). A stranger's account (8) installed it too,
 * as anyone may with a public app.
 */
beforeEach(function (): void {
    configureFakeGitHubApp();
    config()->set('yak.channels.github.app_bot_login_override', 'yak-acme[bot]');
    Http::preventStrayRequests();
    $this->jane = User::factory()->create();
    $this->jane->forceFill(['github_id' => 101, 'github_login' => 'jane-cooper', 'github_linked_at' => now(), 'github_access_token' => 'gho_token'])->save();
});

/** @return array<string, mixed> */
function accessInstallationOf(int $id, int $accountId, string $login, string $type = 'User', ?string $suspendedAt = null): array
{
    return ['id' => $id, 'account' => ['id' => $accountId, 'login' => $login, 'type' => $type], 'suspended_at' => $suspendedAt];
}

/** @return array<string, mixed> */
function accessRepositoryOf(int $id, string $fullName, string $pushedAt = '2026-01-01T00:00:00Z'): array
{
    return ['id' => $id, 'full_name' => $fullName, 'name' => explode('/', $fullName)[1], 'default_branch' => 'main', 'private' => true, 'pushed_at' => $pushedAt, 'permissions' => ['admin' => true, 'pull' => true]];
}

/** @param list<array<string, mixed>> $installations */
function accessGitHubWithAccounts(array $installations, int $appStatus = 200): void
{
    Http::fake([
        'api.github.com/user/installations?*' => Http::response(['installations' => $installations]),
        'api.github.com/user/installations/99999/repositories*' => Http::response(['repositories' => [accessRepositoryOf(1, 'acme/site', '2026-01-02T00:00:00Z')]]),
        'api.github.com/user/installations/7/repositories*' => Http::response(['repositories' => [accessRepositoryOf(2, 'jane-cooper/trail-maps', '2026-01-03T00:00:00Z')]]),
        'api.github.com/apps/yak-acme' => Http::response([], $appStatus),
    ]);
}

/** Every token names its installation, so a request shows which account it was made for. */
function accessTokensByInstallation(): array
{
    return ['api.github.com/app/installations/*/access_tokens' => fn (Request $request) => Http::response([
        'token' => 'token-of-' . explode('/', $request->url())[5],
        'expires_at' => now()->addHour()->toIso8601String(),
        'repository_selection' => 'selected',
        'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories'] ?? []),
        'permissions' => $request['permissions'] ?? [],
    ], 201)];
}

function accessPersonalRepository(string $fullName = 'jane-cooper/trail-maps', array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => $fullName, 'github_full_name' => $fullName, 'github_installation_id' => 7, ...$attributes]);
}

it('lists the personal repositories beside the company ones through the one GitHub connection', function (): void {
    accessGitHubWithAccounts([accessInstallationOf(99999, 50, 'acme', 'Organization'), accessInstallationOf(8, 666, 'stranger'), accessInstallationOf(7, 101, 'jane-cooper')]);

    $fetched = app(InstallationRepositories::class)->fetch($this->jane, 99999);

    expect(array_column($fetched['repositories'], 'installation_id', 'full_name'))->toBe(['jane-cooper/trail-maps' => 7])
        ->and(array_column($fetched['repositories'], 'full_name'))->toBe(['jane-cooper/trail-maps', 'acme/site'])
        ->and($fetched['accounts'])->toBe([
            ['login' => 'acme', 'isPersonal' => false, 'state' => 'connected', 'url' => null],
            ['login' => 'jane-cooper', 'isPersonal' => true, 'state' => 'connected', 'url' => 'https://github.com/settings/installations/7'],
        ]);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'installations/8/'));
});

it('says how the person gets their own repositories in', function (int $appStatus, array $installations, string $state, ?string $url): void {
    accessGitHubWithAccounts([accessInstallationOf(99999, 50, 'acme', 'Organization'), ...$installations], $appStatus);

    $fetched = app(InstallationRepositories::class)->fetch($this->jane, 99999);

    expect($fetched['accounts'][1])->toBe(['login' => 'jane-cooper', 'isPersonal' => true, 'state' => $state, 'url' => $url])
        ->and(array_column($fetched['repositories'], 'full_name'))->toBe(['acme/site']);
})->with([
    'nothing chosen yet' => [200, [], 'none', 'https://github.com/apps/yak-acme/installations/new/permissions?suggested_target_id=101'],
    'access suspended' => [200, [accessInstallationOf(7, 101, 'jane-cooper', 'User', '2026-01-01T00:00:00Z')], 'none', 'https://github.com/apps/yak-acme/installations/new/permissions?suggested_target_id=101'],
    'the app is private to the company' => [404, [], 'private', null],
    'GitHub gives no clear answer' => [500, [], 'none', 'https://github.com/apps/yak-acme/installations/new/permissions?suggested_target_id=101'],
]);

it('shows one account when the company installation is the person itself', function (): void {
    accessGitHubWithAccounts([accessInstallationOf(99999, 101, 'jane-cooper')]);

    expect(app(InstallationRepositories::class)->fetch($this->jane, 99999)['accounts'])->toBe([['login' => 'jane-cooper', 'isPersonal' => true, 'state' => 'connected', 'url' => null]]);
});

it('follows a repository to a new installation and to another account', function (): void {
    $reinstalled = accessPersonalRepository(attributes: ['github_repo_id' => 2, 'github_installation_id' => 5]);
    $transferred = accessPersonalRepository('acme/site', ['github_repo_id' => 1]);
    $untouched = accessPersonalRepository('priya/notes', ['github_repo_id' => 3, 'github_installation_id' => 9]);
    accessGitHubWithAccounts([accessInstallationOf(99999, 50, 'acme', 'Organization'), accessInstallationOf(7, 101, 'jane-cooper')]);

    app(InstallationRepositories::class)->fetch($this->jane, 99999);

    expect($reinstalled->refresh()->github_installation_id)->toBe(7)
        ->and($transferred->refresh()->github_installation_id)->toBeNull()
        ->and($untouched->refresh()->github_installation_id)->toBe(9);
});

it('follows a company repository that moved to the account of a person', function (): void {
    $moved = Repository::factory()->create(['slug' => 'jane-cooper/trail-maps', 'github_repo_id' => 2, 'github_installation_id' => null]);
    accessGitHubWithAccounts([accessInstallationOf(99999, 50, 'acme', 'Organization'), accessInstallationOf(7, 101, 'jane-cooper')]);

    app(InstallationRepositories::class)->fetch($this->jane, 99999);

    expect($moved->refresh()->github_installation_id)->toBe(7);
});

it('stores the installation of a personal repository that is added, whatever the browser sends', function (): void {
    Queue::fake();
    Cache::put('sentry-projects', [], 300);
    offerRepositories($this->jane, ['full_name' => 'jane-cooper/trail-maps', 'installation_id' => 7], 'acme/widgets');
    $item = fn (string $fullName): array => ['selected_github_repo' => $fullName, 'name' => explode('/', $fullName)[1], 'default_branch' => 'main', 'ci_system' => 'none', 'sentry_projects' => [], 'pr_review_enabled' => false, 'github_installation_id' => 8];

    $this->actingAs($this->jane)->post(route('repos.bulk-store'), ['repositories' => [$item('jane-cooper/trail-maps'), $item('acme/widgets')], 'apply_to_open_prs' => false])->assertSessionHasNoErrors();

    $stored = Repository::query()->withoutGlobalScopes()->pluck('github_installation_id', 'slug');
    expect($stored['jane-cooper/trail-maps'])->toBe(7)->and($stored['acme/widgets'])->toBeNull();
});

it('stores the installation of a personal repository that is added by itself', function (): void {
    Queue::fake();
    offerRepositories($this->jane, ['full_name' => 'jane-cooper/trail-maps', 'installation_id' => 7]);

    $this->actingAs($this->jane)->post(route('repos.store'), [
        'selected_github_repo' => 'jane-cooper/trail-maps', 'name' => 'trail-maps', 'git_url' => 'https://github.com/jane-cooper/trail-maps.git', 'default_branch' => 'main', 'ci_system' => 'none',
    ])->assertSessionHasNoErrors();

    expect(Repository::query()->withoutGlobalScopes()->where('slug', 'jane-cooper/trail-maps')->value('github_installation_id'))->toBe(7);
});

it('detects the CI system of a personal repository with the token of its account', function (): void {
    Queue::fake();
    offerRepositories($this->jane, ['full_name' => 'jane-cooper/trail-maps', 'installation_id' => 7]);
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/repos/jane-cooper/trail-maps/contents/*' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer token-of-7') && str_ends_with($request->url(), 'workflows')
            ? Http::response([['name' => 'ci.yml']])
            : Http::response([], 404),
    ]);
    $detect = fn () => $this->actingAs($this->jane)->getJson(route('repos.github-detect', ['full_name' => 'jane-cooper/trail-maps']));

    $detect()->assertJsonPath('state', 'loading');
    Queue::pushed(RefreshRemoteReadJob::class)->each->handle();

    $detect()->assertJson(['ciSystem' => 'github_actions', 'state' => 'ready']);

    // The answer is cached now, and still only for somebody who may add the repository.
    $other = User::factory()->withGitHub(555, 'other')->create();
    offerRepositories($other, 'acme/widgets');
    $this->actingAs($other)->getJson(route('repos.github-detect', ['full_name' => 'jane-cooper/trail-maps']))->assertExactJson(['ciSystem' => 'none', 'state' => 'ready']);
});

it('asks GitHub again in the background when the person comes back from choosing', function (): void {
    Queue::fake();
    offerRepositories($this->jane, 'acme/widgets');

    $this->actingAs($this->jane)->from(route('repos.create'))->post(route('repos.github-accounts.check'))->assertRedirect(route('repos.create'));

    $catalog = app(InstallationRepositories::class)->catalog($this->jane);
    expect($catalog['state'])->toBe('refreshing')->and($catalog['repositories'])->toHaveCount(1)
        // What the page still lists can be added meanwhile, as long as GitHub said so lately.
        ->and(app(InstallationRepositories::class)->offeredTo($this->jane, 'acme/widgets'))->not->toBeNull();
    Queue::assertPushed(RefreshRemoteReadJob::class);

    $this->travel(16)->minutes();
    expect(app(InstallationRepositories::class)->offeredTo($this->jane, 'acme/widgets'))->toBeNull();
});

it('reads each repository with the token of its own account', function (): void {
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);
    Http::fake([...accessTokensByInstallation(), 'api.github.com/repos/*' => Http::response(['id' => 1])]);

    app(AppService::class)->getRepository(99999, 'jane-cooper/trail-maps');
    app(AppService::class)->getRepository(99999, 'acme/site');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'jane-cooper/trail-maps') && $request->hasHeader('Authorization', 'Bearer token-of-7'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'acme/site') && $request->hasHeader('Authorization', 'Bearer token-of-99999'));
});

it('never uses the company token in a call about a personal repository', function (): void {
    accessPersonalRepository();
    Http::fake([...accessTokensByInstallation(), 'api.github.com/*' => Http::response([])]);
    $service = app(AppService::class);
    $called = 0;

    foreach ((new ReflectionClass(AppService::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $parameters = $method->getParameters();
        $names = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        if (($names[0] ?? null) !== 'installationId' || array_intersect(['repoSlug', 'repoFullName'], $names) === []) {
            continue;
        }

        $arguments = array_map(fn (ReflectionParameter $parameter): mixed => match (true) {
            $parameter->getName() === 'installationId' => 99999,
            in_array($parameter->getName(), ['repoSlug', 'repoFullName'], true) => 'jane-cooper/trail-maps',
            $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
            $parameter->allowsNull() => null,
            default => match ((string) $parameter->getType()) {
                'int' => 1, 'bool' => false, 'array' => ['x' => 'x'], default => 'x',
            },
        }, $parameters);

        // An empty answer from GitHub is wrong for many calls; which token asked is all that counts here.
        rescue(fn (): mixed => $method->invokeArgs($service, $arguments), report: false);
        $called++;
    }

    $companyCalls = Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-of-99999'))->map(fn (array $pair): string => $pair[0]->method() . ' ' . $pair[0]->url())->values()->all();
    expect($called)->toBeGreaterThan(80)->and($companyCalls)->toBe([]);
});

it('gives the sandbox of a personal repository a token that names no company repository', function (): void {
    $repository = accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/secret']);
    Process::fake();
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/app/installations/7' => Http::response(['account' => ['login' => 'jane-cooper'], 'permissions' => ['contents' => 'write', 'metadata' => 'read']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repositories' => [[...accessRepositoryOf(2, 'jane-cooper/trail-maps'), 'clone_url' => ''], [...accessRepositoryOf(3, 'jane-cooper/diary'), 'clone_url' => '']]]),
    ]);

    app(IncusSandboxManager::class)->injectGitCredentials('box', $repository);

    $tokens = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request['repositories']));
    expect($tokens)->not->toBeEmpty();
    $tokens->each(fn (array $pair) => expect($pair[0]->url())->toContain('/installations/7/')->and($pair[0]['repositories'])->toBe(['trail-maps']));
    expect((new RepositoryReach(app(AppService::class), 7))->ownNames(['acme/secret', 'jane-cooper/trail-maps']))->toBe(['trail-maps']);
});

it('keeps a thread in one GitHub account', function (string $primary, string $extra): void {
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);
    $refusal = "{$extra} belongs to another GitHub account. Start a new thread for it.";
    $thread = Thread::factory()->create(['repo' => $primary]);
    $thread->repositories()->create(['repo' => $primary, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    expect(fn () => app(ThreadStarter::class)->start($this->jane, $primary, TaskMode::Fix, 'Fix it', null, null, extraRepositories: [['repo' => $extra, 'role' => 'context']]))
        ->toThrow(ValidationException::class, $refusal)
        ->and(app(AddRepository::class)->add($thread, $extra, RepositoryRole::Context, '')->message)->toBe($refusal)
        // Research runs in the sandbox of the thread that asked for it.
        ->and(fn () => app(StackRules::class)->resolveChildRepo($thread, ThreadKind::Research, $extra))->toThrow(StackRuleViolation::class, $refusal);
})->with([['acme/site', 'jane-cooper/trail-maps'], ['jane-cooper/trail-maps', 'acme/site']]);

it('lets a thread without a repository take a personal one, and then no company one', function (): void {
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);
    $mix = app(RepositoryMix::class);
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    $thread->repositories()->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    expect($mix->otherAccountInThread($thread, 'jane-cooper/trail-maps'))->toBeNull()
        ->and($mix->otherAccountInThread($thread, 'acme/site'))->toBeNull()
        ->and($mix->otherAccount(Repository::WORKSPACE_SLUG, 'jane-cooper/trail-maps', 'acme/site'))->not->toBeNull();

    $thread->repositories()->create(['repo' => 'jane-cooper/trail-maps', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/trail-maps']);

    $refusal = 'acme/site belongs to another GitHub account. Start a new thread for it.';
    expect(app(AddRepository::class)->add($thread, 'acme/site', RepositoryRole::Context, '')->message)->toBe($refusal)
        ->and(fn () => app(StackRules::class)->resolveChildRepo($thread, ThreadKind::Research, 'acme/site'))->toThrow(StackRuleViolation::class, $refusal);
});

/** @param list<User> $people everyone who asked something in the thread */
function accessThreadAskedBy(array $people): Thread
{
    $thread = Thread::factory()->create(['repo' => Repository::workspace()->slug, 'owner_user_id' => $people[0]->id, 'created_by_user_id' => $people[0]->id]);

    foreach ($people as $person) {
        YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $person->id]);
    }

    return $thread;
}

it('says that a personal repository is not on Yak yet only where that gives nothing away', function (int $installationId, int $accountId, bool $isPrivate, bool $isTeammateAsking, string $cause): void {
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/repos/*/installation' => Http::response(['id' => $installationId, 'account' => ['id' => $accountId]]),
        'api.github.com/repos/*' => Http::response([...accessRepositoryOf(2, 'jane-cooper/trail-maps'), 'private' => $isPrivate]),
    ]);
    $thread = accessThreadAskedBy($isTeammateAsking ? [$this->jane, User::factory()->withGitHub()->create()] : [$this->jane]);

    expect(app(RepositoryAccess::class)->check('jane-cooper/trail-maps', $thread)->cause)->toBe($cause);
    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-of-99999') || $request->hasHeader('Authorization', 'Bearer token-of-8'));
})->with([
    'its owner asks' => [7, 101, true, false, 'not_in_yak'],
    'a teammate asks too' => [7, 101, true, true, 'app_missing'],
    'a teammate asks about a public one' => [7, 101, false, true, 'not_in_yak'],
    'a stranger installed the app' => [8, 666, false, false, 'app_missing'],
]);

it('shows the owner the card that connects their repository when Yak wants to add it', function (): void {
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/repos/*/installation' => Http::response(['id' => 7, 'account' => ['id' => 101]]),
        'api.github.com/repos/*' => Http::response(accessRepositoryOf(2, 'jane-cooper/trail-maps')),
    ]);
    $thread = accessThreadAskedBy([$this->jane]);

    app(AddRepository::class)->add($thread, 'jane-cooper/trail-maps', RepositoryRole::Context, 'needs it');

    expect(app(RepositoryCardPublisher::class)->latest($thread->id, 'jane-cooper/trail-maps')['cause'])->toBe('not_in_yak');
});

it('keeps a private personal repository a secret in work that nobody asked for', function (): void {
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/repos/*/installation' => Http::response(['id' => 7, 'account' => ['id' => 101]]),
        'api.github.com/repos/*' => Http::response(accessRepositoryOf(2, 'jane-cooper/trail-maps')),
    ]);
    $thread = Thread::factory()->create(['repo' => Repository::workspace()->slug, 'owner_user_id' => null, 'created_by_user_id' => null]);

    expect(app(RepositoryAccess::class)->check('jane-cooper/trail-maps', $thread)->cause)->toBe('app_missing');
});

it('reaches a repository on Yak through its stored installation only, also when its owner disconnected GitHub', function (int $stored, bool $isOwnerConnected, bool $isAllowed): void {
    accessPersonalRepository(attributes: ['github_installation_id' => $stored]);
    $isOwnerConnected || $this->jane->forceFill(['github_id' => null])->save();
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/repos/*/installation' => Http::response(['id' => 7, 'account' => ['id' => 101]]),
        'api.github.com/repos/*' => Http::response(accessRepositoryOf(2, 'jane-cooper/trail-maps')),
    ]);

    expect(app(RepositoryAccess::class)->check('jane-cooper/trail-maps')->allowed)->toBe($isAllowed);
})->with([
    'the stored installation' => [7, true, true],
    'the owner disconnected GitHub' => [7, false, true],
    'another installation than the stored one' => [5, true, false],
]);

it('refuses an upload that brings another GitHub account into a thread', function (): void {
    $personal = accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);
    $company = Repository::factory()->create(['slug' => 'acme/api']);
    $thread = Thread::factory()->create(['repo' => 'acme/site']);
    $creator = app(TeleportThreadCreator::class);

    expect(fn () => $creator->arrangeForThread($thread, [['repo' => $personal->slug, 'role' => 'primary']], [$personal]))
        ->toThrow(TeleportError::class, 'jane-cooper/trail-maps belongs to another GitHub account. Start a new thread for it.')
        ->and($creator->arrangeForThread($thread, [['repo' => $company->slug, 'role' => 'primary']], [$company])['repositories'])->toBe([$company]);
});

it('knows the account of a repository whose name is typed in another case', function (): void {
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);

    expect(app(RepositoryMix::class)->otherAccount('ACME/site', 'Jane-Cooper/Trail-Maps'))->not->toBeNull()
        ->and(app(RepositoryMix::class)->otherAccount('acme/site', 'acme/not-on-yak'))->toBeNull();
});

it('syncs the other repositories when a personal account removed the app', function (string $command, string $column, mixed $expected): void {
    accessPersonalRepository(attributes: ['github_repo_id' => 2, 'description' => null]);
    $company = Repository::factory()->create(['slug' => 'acme/site', 'github_repo_id' => null, 'description' => null]);
    Http::fake([
        'api.github.com/app/installations/7/access_tokens' => Http::response([], 404),
        ...accessTokensByInstallation(),
        'api.github.com/repos/acme/site' => Http::response(['id' => 1, 'full_name' => 'acme/site', 'description' => 'The site']),
    ]);

    $this->artisan($command)->assertSuccessful()->expectsOutputToContain('jane-cooper/trail-maps');

    expect($company->refresh()->{$column})->toBe($expected);
})->with([['yak:sync-github-repo-identity', 'github_repo_id', 1], ['yak:sync-repo-descriptions', 'description', 'The site']]);

it('still lists the company pull requests when a personal account no longer answers', function (): void {
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/site']);
    Http::fake([
        'api.github.com/app/installations/7/access_tokens' => Http::response([], 404),
        ...accessTokensByInstallation(),
        'api.github.com/graphql' => function (Request $request) {
            // GitHub refuses a search that names an account the token cannot see.
            expect($request['variables']['search'])->not->toContain('user:jane-cooper');

            return Http::response(['data' => ['search' => ['nodes' => [['number' => 5, 'title' => 'Fix', 'url' => 'https://github.com/acme/site/pull/5', 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'fix', 'author' => ['login' => 'jane-cooper'], 'repository' => ['nameWithOwner' => 'acme/site']]]]]]);
        },
    ]);

    expect(array_column(app(OpenWorkList::class)->fetchMine($this->jane), 'number'))->toBe([5]);
});

it('names a personal repository in the sandbox token as soon as its owner chose it, and no longer once they took it away', function (): void {
    $dotfiles = accessPersonalRepository('jane-cooper/dotfiles');
    $listed = ['jane-cooper/dotfiles'];
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/app/installations/7' => Http::response(['account' => ['login' => 'jane-cooper']]),
        'api.github.com/installation/repositories*' => function () use (&$listed) {
            return Http::response(['total_count' => count($listed), 'repositories' => array_map(fn (string $fullName): array => [...accessRepositoryOf(2, $fullName), 'clone_url' => ''], $listed)]);
        },
    ]);
    $reach = new RepositoryReach(app(AppService::class), 7);
    expect($reach->namesFor($dotfiles))->toBe(['dotfiles']);

    $trailMaps = accessPersonalRepository();
    $listed = ['jane-cooper/dotfiles', 'jane-cooper/trail-maps'];
    expect($reach->namesFor($trailMaps))->toEqualCanonicalizing(['dotfiles', 'trail-maps']);

    $listed = ['jane-cooper/trail-maps'];
    expect($reach->namesFor($trailMaps))->toBe(['trail-maps']);
});

it('names no repository in a personal sandbox token that its owner took the app off', function (): void {
    $repository = accessPersonalRepository();
    accessPersonalRepository('jane-cooper/dotfiles');
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/app/installations/7' => Http::response(['account' => ['login' => 'jane-cooper']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[...accessRepositoryOf(2, 'jane-cooper/trail-maps'), 'clone_url' => '']]]),
    ]);

    expect((new RepositoryReach(app(AppService::class), 7))->namesFor($repository))->toBe(['trail-maps']);
});

it('gives a thread with a personal repository tokens of that account only', function (string $primary): void {
    Repository::workspace();
    accessPersonalRepository();
    Repository::factory()->create(['slug' => 'acme/secret']);
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/app/installations/7' => Http::response(['account' => ['login' => 'jane-cooper'], 'permissions' => ['contents' => 'write', 'metadata' => 'read']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repositories' => [[...accessRepositoryOf(2, 'jane-cooper/trail-maps'), 'clone_url' => ''], [...accessRepositoryOf(3, 'jane-cooper/diary'), 'clone_url' => '']]]),
    ]);
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => $primary]);
    $thread->repositories()->create(['repo' => $primary, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    if ($primary === Repository::WORKSPACE_SLUG) {
        $thread->repositories()->create(['repo' => 'jane-cooper/trail-maps', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/trail-maps']);
    }

    $sandbox->create($thread);
    $sandbox->start($thread);

    app(ThreadGitHubCredentials::class)->install($thread);

    $tokens = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request['repositories']));
    expect($tokens)->not->toBeEmpty();
    $tokens->each(fn (array $pair) => expect($pair[0]->url())->toContain('/installations/7/')->and($pair[0]['repositories'])->toBe(['trail-maps']));
})->with(['as the primary' => 'jane-cooper/trail-maps', 'in a thread that started without a repository' => Repository::WORKSPACE_SLUG]);

/** @return array<string, mixed> a pull request as the GraphQL search answers it */
function accessFoundPullRequest(string $fullName, int $number, string $updatedAt): array
{
    return ['number' => $number, 'title' => 'Fix', 'url' => "https://github.com/{$fullName}/pull/{$number}", 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'fix', 'author' => ['login' => 'jane-cooper'], 'updatedAt' => $updatedAt, 'repository' => ['nameWithOwner' => $fullName]];
}

it('lists the personal and the company pull requests of a person, the newest first', function (): void {
    askGitHubWhoOpensRepositories();
    letOpen(accessPersonalRepository(), RepositoryPermission::Admin, $this->jane);
    accessPersonalRepository('priya/notes', ['github_installation_id' => 9, 'people_read_at' => now()]);
    Repository::factory()->create(['slug' => 'acme/site']);
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/graphql' => fn (Request $request) => Http::response(['data' => ['search' => ['nodes' => $request->hasHeader('Authorization', 'Bearer token-of-7')
            ? [accessFoundPullRequest('jane-cooper/trail-maps', 1, '2026-01-03T00:00:00Z'), accessFoundPullRequest('jane-cooper/trail-maps', 2, '2026-01-01T00:00:00Z')]
            : [accessFoundPullRequest('acme/site', 5, '2026-01-02T00:00:00Z')]]]]),
    ]);

    $mine = app(OpenWorkList::class)->fetchMine($this->jane);

    expect(array_column($mine, 'number'))->toBe([1, 5, 2])->and($mine[0]['repo'])->toBe('jane-cooper/trail-maps')->and($mine[0])->not->toHaveKey('updatedAt');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'installations/9/'));
});

it('stops asking personal accounts before the job runs out of time', function (): void {
    foreach (range(11, 20) as $installationId) {
        accessPersonalRepository("person-{$installationId}/notes", ['github_installation_id' => $installationId]);
    }

    Repository::factory()->create(['slug' => 'acme/site']);
    $asked = [];
    Http::fake([
        ...accessTokensByInstallation(),
        'api.github.com/graphql' => function (Request $request) use (&$asked) {
            $asked[] = $request->header('Authorization')[0];
            $this->travel(8)->seconds();

            return Http::response(['data' => ['r0' => ['pullRequest' => ['state' => 'OPEN', ...array_diff_key(accessFoundPullRequest('acme/site', 5, ''), ['repository' => true])]]]]);
        },
    ]);

    app(OpenWorkList::class)->fetchByNumber(5);

    expect($asked)->toHaveCount(4)->and($asked[0])->toBe('Bearer token-of-99999');
});
