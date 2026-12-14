<?php

use App\Enums\GitHubVisibility;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\RepositoryBecamePublic;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadNoticeData;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PublicRepos\StopThreadsOfPublicRepo;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

function threadIn(Repository $repository, array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => $repository->slug, ...$attributes]);
}

function runFor(Thread $thread, TurnState $state = TurnState::Completed): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);
}

it('limits a thread on a public repo, also when the visibility is unknown', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $unknown = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/unsure']);

    expect(threadIn($public)->hasPublicRepoLimits())->toBeTrue()
        ->and(threadIn($unknown)->hasPublicRepoLimits())->toBeTrue();
});

it('does not limit a thread on a private repo, in the workspace or without a repository row', function (): void {
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $workspace = Repository::workspace();

    expect(threadIn($private)->hasPublicRepoLimits())->toBeFalse()
        ->and(threadIn($workspace)->hasPublicRepoLimits())->toBeFalse()
        ->and(Thread::factory()->create(['repo' => 'acme/missing'])->hasPublicRepoLimits())->toBeFalse()
        ->and(Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY])->lostPrivateAccess())->toBeFalse();
});

it('limits a thread that gets its public repo before its first run', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $thread = Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]);

    $thread->update(['repo' => $public->slug]);

    expect($thread->fresh()->hasPublicRepoLimits())->toBeTrue();
});

it('keeps the limits when the repo becomes private, and never limits a thread that has runs later', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $limited = threadIn($public);
    runFor($limited);

    $public->update(['github_visibility' => GitHubVisibility::Private]);
    $limited->update(['repo' => $private->slug, 'title' => 'Moved']);
    $limited->forceFill(['has_public_repo_limits' => false])->save();

    $unlimited = threadIn($private);
    runFor($unlimited);
    $unlimited->update(['repo' => $public->slug]);
    $public->update(['github_visibility' => GitHubVisibility::Public]);

    expect($limited->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($unlimited->fresh()->hasPublicRepoLimits())->toBeFalse()
        ->and($unlimited->fresh()->lostPrivateAccess())->toBeTrue();
});

it('gives a research sub-thread the limits of its parent, whatever repo it reads', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $private = Repository::factory()->create(['slug' => 'acme/closed']);

    $privateParent = threadIn($private, ['sandbox_container' => 'yak-parent']);
    $readsPublic = Thread::factory()->child($privateParent)->create(['kind' => ThreadKind::Research, 'repo' => $public->slug, 'sandbox_container' => 'yak-parent']);
    $limitedParent = threadIn($public, ['sandbox_container' => 'yak-limited']);
    $readsPrivate = Thread::factory()->child($limitedParent)->create(['kind' => ThreadKind::Research, 'repo' => $private->slug, 'sandbox_container' => 'yak-limited']);

    expect($readsPublic->fresh()->hasPublicRepoLimits())->toBeFalse()
        ->and($readsPublic->fresh()->lostPrivateAccess())->toBeFalse()
        ->and($readsPrivate->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($readsPrivate->fresh()->lostPrivateAccess())->toBeFalse();
});

it('stops a thread with private access when its repo becomes public', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $user = User::factory()->create();
    $thread = threadIn($repository);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    runFor($thread);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($repository);

    expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and(fn () => app(ThreadTurns::class)->start($task, 'Go on', $user, null, TaskRunKind::Initial))->toThrow(ThreadActionRefused::class)
        ->and(ThreadPublishGuard::publish($thread->fresh(), fn () => test()->fail('pushed')))->toBeFalse();
});

it('interrupts the running turn of such a thread and keeps its sandbox', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt')->once();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $thread = threadIn($repository, ['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread']);
    $run = runFor($thread, TurnState::Running);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($repository);

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->fresh()->sandbox_container)->toBe('yak-thread');
});

it('limits instead of stopping a thread that never ran, and leaves limited, closed, research and stopped threads alone', function (): void {
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $fresh = threadIn($repository);
    $closed = threadIn($repository, ['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    runFor($closed);
    $research = Thread::factory()->child(threadIn($repository))->create(['kind' => ThreadKind::Research]);
    runFor($research);
    $stopped = threadIn($repository, ['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()->subDay()]);
    runFor($stopped);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($repository);
    RepositoryBecamePublic::dispatch($repository);

    expect($fresh->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($fresh->fresh()->blocked_reason)->toBeNull()
        ->and($closed->fresh()->blocked_reason)->toBeNull()
        ->and($research->fresh()->blocked_reason)->toBeNull()
        ->and($stopped->fresh()->blocked_at->isToday())->toBeFalse();
});

it('stops the sub-threads of a stopped thread that work in the repo', function (): void {
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $parent = threadIn($repository);
    runFor($parent);
    $child = Thread::factory()->child($parent)->create();
    runFor($child);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    app(StopThreadsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    expect($parent->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic);
});

it('lets a limited thread push', function (): void {
    $thread = threadIn(Repository::factory()->public()->create(['slug' => 'acme/open']));
    runFor($thread);
    $pushed = false;

    $result = ThreadPublishGuard::publish($thread->fresh(), function () use (&$pushed): void {
        $pushed = true;
    });

    expect($result)->toBeTrue()->and($pushed)->toBeTrue();
});

it('refuses a turn while the visibility is unknown, keeps the queued message and starts it once the repo is known private', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $user = User::factory()->create();
    $thread = threadIn($repository, ['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    runFor($thread);

    $repository->update(['github_visibility' => null]);
    $message = app(ThreadTurns::class)->steer($thread->fresh(), 'Later', $user, null, source: 'thread', isQueueOnly: true);

    expect($thread->fresh()->blocked_reason)->toBeNull()
        ->and($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and(fn () => app(ThreadTurns::class)->startRequest($task, $message->id))->toThrow(ThreadActionRefused::class)
        ->and(app(QueuedMessageRunner::class)->startNext($thread->fresh()))->toBeNull()
        ->and($message->fresh())->not->toBeNull();

    $repository->update(['github_visibility' => GitHubVisibility::Private]);

    expect(app(QueuedMessageRunner::class)->startNext($thread->fresh()))->not->toBeNull();
});

it('shows the sentence about the repo that became public', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $thread = threadIn($repository, ['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic]);

    $notice = ThreadNoticeData::for($thread->fresh(), User::factory()->create());

    expect($notice['kind'])->toBe('repository_became_public')
        ->and($notice['body'])->toBe('acme/closed is public on GitHub now. This thread had private access, so Yak stopped it. Start a new thread to go on.');
});
