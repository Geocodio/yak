<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackRules;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\ThreadRequestStatus;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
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
    Repository::workspace();
    Repository::factory()->create(['slug' => 'acme/website']);
});

function workspaceParent(): Thread
{
    $owner = User::factory()->create();
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'repo' => Repository::WORKSPACE_SLUG, 'branch' => null, 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    return $parent;
}

it('sub-threads may name any active repository', function () {
    $parent = workspaceParent();

    expect(app(StackRules::class)->refusalForSpawn($parent, $parent->owner()->first()))->toBeNull();

    $child = app(ChildSpawner::class)->spawn($parent, 'site-copy', 'Update the site.', ThreadKind::Implement, null, null, 'acme/website');

    expect($child->repo)->toBe('acme/website')
        ->and($child->primaryRepository->repo)->toBe('acme/website');
});

it('a repository thread cannot hand the workspace to a sub-thread', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/website']);

    expect(fn () => app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, Repository::WORKSPACE_SLUG))->toThrow(StackRuleViolation::class);
});

it('the old unknown state still asks for the repository', function () {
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
    $thread = workspaceParent();

    $prompt = ThreadRepositoryPrompt::section($thread);

    expect($prompt)->toContain('No repository')
        ->and($prompt)->toContain('.yak-artifacts/shared/')
        ->and($prompt)->toContain('add_repository')
        ->and(ThreadRepositoryPrompt::section(Thread::factory()->create()))->toBe('');
});
