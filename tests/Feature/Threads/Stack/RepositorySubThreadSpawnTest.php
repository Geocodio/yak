<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\StackRuleViolation;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackToolRouter;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
});

function allowSubThreadRepositories(bool $isAllowed = true): void
{
    app()->instance(RepositoryAccess::class, new class($isAllowed) extends RepositoryAccess
    {
        public function __construct(private bool $isAllowed) {}

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult($this->isAllowed, $this->isAllowed ? null : "Install the Yak GitHub app on {$slug}, or ask an admin.");
        }
    });
}

function spawningThread(array $attributes = []): Thread
{
    allowSubThreadRepositories();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Repository::factory()->create(['slug' => 'acme/website']);
    $parent = Thread::factory()->create(['repo' => 'acme/widgets', 'branch' => 'yak/parent-work', 'claude_account_id' => ClaudeAccount::factory()->create()->id, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace/widgets']);

    return $parent;
}

function spawnSubThreadInRepo(Thread $parent, ?string $repo, ThreadKind $kind = ThreadKind::Implement, string $name = 'site-copy'): Thread
{
    return app(ChildSpawner::class)->spawn($parent, $name, 'Update the site.', $kind, null, null, $repo);
}

function repositoryCardsOf(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'repository')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
}

it('gives a sub-thread in another repository its own repository, row and task', function () {
    $parent = spawningThread();

    $child = spawnSubThreadInRepo($parent, 'acme/website');

    $row = $child->primaryRepository;
    expect([$child->repo, $child->branch, $child->queued_for_slot_at])->toBe(['acme/website', 'yak/yak/parent-work/site-copy', null])
        ->and([$row->repo, $row->sandbox_path, $row->branch])->toBe(['acme/website', '/workspace', $child->branch])
        ->and(YakTask::query()->where('thread_id', $child->id)->value('repo'))->toBe('acme/website');
});

it('treats the repository of the parent as none given, and finds a repository whatever its case', function () {
    $parent = spawningThread();
    Repository::factory()->create(['slug' => 'Acme/Docs']);

    $same = spawnSubThreadInRepo($parent, 'acme/widgets', name: 'same');
    $docs = spawnSubThreadInRepo($parent, 'acme/docs', name: 'docs');

    expect([$same->repo, $same->primaryRepository->sandbox_path])->toBe(['acme/widgets', '/workspace/widgets'])
        ->and($docs->repo)->toBe('Acme/Docs');
});

it('points a research sub-thread of another repository at a read-only checkout without a branch', function () {
    $child = spawnSubThreadInRepo(spawningThread(), 'acme/website', ThreadKind::Research, 'look');

    expect([$child->repo, $child->branch, $child->primaryRepository->sandbox_path])->toBe(['acme/website', null, '/home/yak/research/look']);
});

it('takes a repository from the spawn_thread tool and asks for the start', function () {
    $parent = spawningThread();

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'site', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => 'acme/website']));

    expect($result->isError)->toBeFalse()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->sole()->repo)->toBe('acme/website');
    Queue::assertPushed(StartChildThreadJob::class);
});

it('keeps the visibility and owner of a private thread', function () {
    $owner = User::factory()->create();

    $child = spawnSubThreadInRepo(spawningThread(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]), 'acme/website');

    expect([$child->visibility, $child->owner_user_id])->toBe([ThreadVisibility::Private, $owner->id]);
});

it('refuses a repository that Yak cannot use for this thread and creates nothing', function (ThreadKind $kind) {
    $parent = spawningThread();
    allowSubThreadRepositories(false);

    expect(fn () => spawnSubThreadInRepo($parent, 'acme/website', $kind))
        ->toThrow(fn (StackRuleViolation $violation) => expect($violation->personMessage)->toBe('Install the Yak GitHub app on acme/website, or ask an admin.'));
    expect(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse()
        ->and(repositoryCardsOf($parent))->toBe([]);
})->with([ThreadKind::Research, ThreadKind::Implement]);

it('refuses a repository that not everyone who asked can open', function () {
    $parent = spawningThread();
    $asker = User::factory()->create();
    YakTask::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/widgets', 'started_by_user_id' => $asker->id, 'author_user_id' => $asker->id]);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'acme/widgets')->sole(), RepositoryPermission::Write, $asker);
    letOpen(Repository::query()->where('slug', 'acme/website')->sole(), RepositoryPermission::Write, User::factory()->create());

    expect(fn () => spawnSubThreadInRepo($parent, 'acme/website'))->toThrow(StackRuleViolation::class, 'Not everyone who asked in this thread can open acme/website on GitHub');
    expect(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();

    letOpen(Repository::query()->where('slug', 'acme/website')->sole(), RepositoryPermission::Write, $asker);
    askGitHubWhoOpensRepositories();

    expect(spawnSubThreadInRepo($parent, 'acme/website')->repo)->toBe('acme/website');
});

it('shows the card that connects a repository only for a request of Claude', function () {
    $parent = spawningThread();
    allowSubThreadRepositories(false);

    expect(fn () => spawnSubThreadInRepo($parent, 'acme/unknown'))->toThrow(StackRuleViolation::class, 'Install the Yak GitHub app on acme/unknown');
    expect(repositoryCardsOf($parent))->toBe([]);

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'x', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => 'acme/unknown']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('Yak cannot reach acme/unknown.')
        ->toContain('Yak continues this request by itself')
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse()
        ->and(repositoryCardsOf($parent))->toHaveCount(1)
        ->and(repositoryCardsOf($parent)[0])->toMatchArray(['repo' => 'acme/unknown', 'state' => 'no_access']);
    Queue::assertNotPushed(StartChildThreadJob::class);
});

it('posts no card when the spawn is refused for another reason', function () {
    $root = spawningThread();
    $subThread = Thread::factory()->child($root)->create(['repo' => 'acme/widgets']);
    allowSubThreadRepositories(false);

    expect(fn () => app(ChildSpawner::class)->spawn($subThread, 'x', 'Go.', ThreadKind::Implement, null, null, 'acme/unknown', showsAccessCard: true))->toThrow(StackRuleViolation::class, 'cannot spawn');
    expect(repositoryCardsOf($subThread))->toBe([]);
});

it('keeps the sub-threads of a limited thread in its repository, with no card and no GitHub call', function (string $repo) {
    $parent = spawningThread();
    Thread::query()->whereKey($parent->id)->toBase()->update(['has_public_repo_limits' => true]);
    $parent->refresh();
    app()->forgetInstance(RepositoryAccess::class);
    Http::fake();

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'x', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => $repo]));

    expect($result->isError)->toBeTrue()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse()
        ->and(repositoryCardsOf($parent))->toBe([]);
    Http::assertNothingSent();
})->with(['a repository Yak knows' => 'acme/website', 'a repository Yak does not know' => 'acme/secret']);

it('refuses research in a repository of another GitHub account, which an implement sub-thread may use', function () {
    $parent = spawningThread();
    $this->partialMock(RepositoryMix::class, fn ($mock) => $mock->shouldReceive('otherAccountInThread')->andReturn('That repository belongs to another account.'));

    expect(fn () => spawnSubThreadInRepo($parent, 'acme/website', ThreadKind::Research, 'look'))->toThrow(StackRuleViolation::class, 'That repository belongs to another account.')
        ->and(spawnSubThreadInRepo($parent, 'acme/website')->repo)->toBe('acme/website');
});

it('refuses a repository that is not active', function () {
    $parent = spawningThread();
    Repository::query()->where('slug', 'acme/website')->update(['is_active' => false]);
    // The real access check, with an installation that reaches the repository, so only the switch can refuse it.
    app()->forgetInstance(RepositoryAccess::class);
    $this->mock(AppService::class, function (MockInterface $github): void {
        $github->allows('installationCovering')->andReturn(['id' => Repository::installationIdFor('acme/website'), 'accountId' => 1]);
        $github->allows('getRepository')->andReturn(['private' => false, 'description' => null, 'language' => null, 'default_branch' => 'main', 'pushed_at' => null]);
    });

    expect(fn () => spawnSubThreadInRepo($parent, 'acme/website'))->toThrow(StackRuleViolation::class, 'acme/website is switched off in Yak');
    expect(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();
});
