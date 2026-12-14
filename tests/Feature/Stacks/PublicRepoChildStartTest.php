<?php

use App\Enums\GitHubVisibility;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SessionFileSync;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $this->parent = Thread::factory()->create([
        'repo' => 'acme/widgets',
        'branch' => 'yak/parent',
        'sandbox_container' => 'yak-thread-parent',
        'sandbox_state' => ThreadSandboxState::Running,
        'claude_account_id' => ClaudeAccount::factory()->create()->id,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $this->parent->id, 'repo' => 'acme/widgets']);
});

function publicRepoChildSpawned(Thread $parent): Thread
{
    return app(ChildSpawner::class)->spawn($parent, 'helper', 'Find every caller.', ThreadKind::Implement, null);
}

function publicRepoChildFailures(Thread $child): int
{
    return StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Failure)->count();
}

it('lets a sub-thread wait while the visibility is unknown and starts it with its brief once the repo is known private', function (): void {
    $child = publicRepoChildSpawned($this->parent);
    $this->repository->update(['github_visibility' => null]);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect($child->fresh()->queued_for_slot_at)->not->toBeNull()
        ->and($child->fresh()->blocked_reason)->toBeNull()
        ->and($child->fresh()->sandbox_container)->toBeNull()
        ->and(publicRepoChildFailures($child))->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse();

    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    app(ChildAwakeLimit::class)->startAllQueued();

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();

    expect($run->prompt)->toContain('Find every caller.')->and($child->fresh()->queued_for_slot_at)->toBeNull();
});

it('blocks a waiting sub-thread once when the unknown visibility turns out public', function (): void {
    $child = publicRepoChildSpawned($this->parent);
    $this->repository->update(['github_visibility' => null]);
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    app(ChildAwakeLimit::class)->startAllQueued();
    app(ChildAwakeLimit::class)->startAllQueued();

    expect($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and(publicRepoChildFailures($child))->toBe(1)
        ->and(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse();
});
