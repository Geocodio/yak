<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\TaskDescription;
use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Remote\RemoteAudience;
use App\Services\RepoDetector;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackRules;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Repository::workspace();
});

/** A thread that works in the workspace only. */
function restScratchThread(array $attributes = []): Thread
{
    Repository::workspace();
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    return $thread;
}

function restChooseAccountFor(User $user): void
{
    Storage::fake('artifacts');
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $user->id]), 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);
}

it('starts a thread without a repository from the dashboard, the API and Slack when the person says so', function () {
    Repository::factory()->create(['slug' => 'acme/app']);
    $user = User::factory()->create();
    restChooseAccountFor($user);

    $this->actingAs($user)->post(route('threads.store'), [
        'repo' => Repository::WORKSPACE_SLUG, 'mode' => 'fix', 'description' => 'Write the support reply',
    ])->assertRedirect();

    $fromDashboard = Thread::query()->latest('id')->firstOrFail();
    expect($fromDashboard->repo)->toBe(Repository::WORKSPACE_SLUG)
        ->and($fromDashboard->isWorkspaceOnly())->toBeTrue()
        ->and($fromDashboard->hasRepository())->toBeTrue()
        ->and($fromDashboard->repositories()->where('role', RepositoryRole::Primary)->value('repo'))->toBe(Repository::WORKSPACE_SLUG);

    $this->post('/api/app/v1/threads', [
        'repo' => Repository::WORKSPACE_SLUG, 'mode' => 'research', 'description' => 'Compare two vendors', 'send_key' => '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f',
    ], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertCreated();

    expect(Thread::query()->latest('id')->firstOrFail()->isWorkspaceOnly())->toBeTrue();

    $result = app(RepoDetector::class)->detect(new TaskDescription(title: 'Help', body: 'Draft a reply --repo=none', channel: 'slack', externalId: 'SLACK-1'));

    expect($result->resolved)->toBeTrue()
        ->and($result->repositories->first()->slug)->toBe(Repository::WORKSPACE_SLUG);
});

it('does not guess the workspace when the person names nothing', function () {
    Repository::factory()->create(['slug' => 'acme/app']);

    $result = app(RepoDetector::class)->detect(new TaskDescription(title: 'Fix', body: 'Fix the login bug', channel: 'slack', externalId: 'SLACK-2'));

    expect($result->repositories->pluck('slug')->all())->toBe(['acme/app']);
});

it('refuses the workspace as an extra repository of a new thread', function () {
    Repository::factory()->create(['slug' => 'acme/app']);
    $user = User::factory()->create();
    restChooseAccountFor($user);

    $this->actingAs($user)->post(route('threads.store'), [
        'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix the bug',
        'repositories' => [['repo' => Repository::WORKSPACE_SLUG, 'role' => 'changes']],
    ])->assertSessionHasErrors('repositories.0.repo');
});

function restQueueWorkspaceSetup(): void
{
    $sandbox = app(SandboxManager::class);
    foreach (range(1, 4) as $ignored) {
        $sandbox->queueExecResult(Process::result());
    }
    $sandbox->queueExecResult(Process::result("@@YAK_BEGIN 0\n\n@@YAK_EXIT 0 0 3\n"));
    $sandbox->queueExecResult(Process::result("@@YAK_INSPECT 0\n@@YAK_HEAD\nabc\n@@YAK_CONFIG\n\n@@YAK_FILES\n\n@@YAK_END\n"));
}

it('add_repository joins a repository with its own branch and pull request', function () {
    useGitHubAppKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.installation_id', 42);
    $thread = restScratchThread(['sandbox_state' => ThreadSandboxState::Running]);
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response([
            'token' => 'ghs_scoped',
            'expires_at' => now()->addHour()->toIso8601String(),
            'repository_selection' => 'selected',
            'repositories' => [['name' => 'docs']],
            'permissions' => $request->data()['permissions'] ?? ['contents' => 'read', 'metadata' => 'read'],
        ], 201),
        ...installationFakes(['contents' => 'write', 'metadata' => 'read'], ['acme/app', 'acme/web', 'acme/docs', 'acme/extra']),
        'api.github.com/repos/acme/docs' => Http::response(['description' => null, 'topics' => []]),
        'api.github.com/repos/*' => Http::response([], 404),
    ]);
    Repository::factory()->create(['slug' => 'acme/docs']);
    restQueueWorkspaceSetup();

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'add_repository', ['repo' => 'acme/docs', 'reason' => 'The docs need the change']));

    $row = $thread->repositories()->where('repo', 'acme/docs')->firstOrFail();
    expect($result->isError)->toBeFalse()
        ->and($row->role)->toBe(RepositoryRole::Changes)
        ->and($row->setup_status)->toBe(RepositorySetupStatus::Ready)
        ->and($row->branch)->toBe("yak/thread-{$thread->id}")
        ->and($row->getsPullRequest())->toBeTrue()
        ->and($thread->refresh()->branch)->toBeNull();
});

it('does not hand out the workspace as a repository to add to a repository thread', function () {
    Repository::factory()->create(['slug' => 'acme/app']);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('call-2', 'add_repository', ['repo' => Repository::WORKSPACE_SLUG]));

    expect($result->isError)->toBeTrue()
        ->and($thread->repositories()->where('repo', Repository::WORKSPACE_SLUG)->exists())->toBeFalse();
});

/** So only the rules of the caller can refuse a repository. */
function restEveryRepositoryIsReachable(): void
{
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }
    });
}

it('lets the sub-thread of a workspace thread name any active repository', function () {
    restEveryRepositoryIsReachable();
    Repository::factory()->create(['slug' => 'acme/website']);
    $owner = User::factory()->create();
    $parent = restScratchThread(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'claude_account_id' => ClaudeAccount::factory()->create()->id]);

    expect(app(StackRules::class)->refusalForSpawn($parent, $parent->owner()->first()))->toBeNull();

    $child = app(ChildSpawner::class)->spawn($parent, 'site-copy', 'Update the site.', ThreadKind::Implement, null, null, 'acme/website');

    expect($child->repo)->toBe('acme/website')
        ->and($child->primaryRepository->repo)->toBe('acme/website');
});

it('does not let a repository thread hand the workspace to a sub-thread', function () {
    restEveryRepositoryIsReachable();
    Repository::factory()->create(['slug' => 'acme/website']);
    $parent = Thread::factory()->create(['repo' => 'acme/website']);

    expect(fn () => app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, Repository::WORKSPACE_SLUG))->toThrow(StackRuleViolation::class);
});

it('still asks for the repository of a thread whose repository is unknown', function () {
    $owner = User::factory()->create();
    $unknown = Thread::factory()->create(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'repo' => Thread::UNKNOWN_REPOSITORY]);
    $workspace = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);

    expect($unknown->hasRepository())->toBeFalse()
        ->and(ThreadRequestStatus::for($unknown)['key'])->toBe('needs_you')
        ->and(ThreadRequestStatus::for($workspace)['key'])->not->toBe('needs_you')
        ->and(app(StackRules::class)->refusalForSpawn($unknown, $owner))->toBeInstanceOf(ThreadActionRefused::class)
        ->and(app(StackRules::class)->refusalForSpawn($unknown, $owner)->errorCode)->toBe(ThreadActionRefused::NO_REPOSITORY);
});

it('tells the agent to hand results over as shared files and to add a repository when the work needs one', function () {
    $thread = restScratchThread();

    $prompt = ThreadRepositoryPrompt::section($thread);

    expect($prompt)->toContain('No repository')
        ->and($prompt)->toContain('.yak-artifacts/shared/')
        ->and($prompt)->toContain('add_repository')
        ->and(ThreadRepositoryPrompt::section(Thread::factory()->create()))->toBe('');
});
