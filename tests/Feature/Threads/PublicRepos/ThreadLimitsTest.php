<?php

use App\Enums\GitHubVisibility;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\RepositoryBecamePublic;
use App\Events\RepositoryKnownNotPublic;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadNoticeData;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\PublicRepos\StopThreadsOfPublicRepo;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Mockery\MockInterface;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

function publicRepoThreadIn(Repository $repository, array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => $repository->slug, ...$attributes]);
}

function publicRepoRunFor(Thread $thread, TurnState $state = TurnState::Completed): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);
}

it('limits a thread on a public repo, also when the visibility is unknown', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $unknown = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/unsure']);

    expect(publicRepoThreadIn($public)->hasPublicRepoLimits())->toBeTrue()
        ->and(publicRepoThreadIn($unknown)->hasPublicRepoLimits())->toBeTrue();
});

it('does not limit a thread on a private repo, in the workspace or without a repository row', function (): void {
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $workspace = Repository::workspace();

    expect(publicRepoThreadIn($private)->hasPublicRepoLimits())->toBeFalse()
        ->and(publicRepoThreadIn($workspace)->hasPublicRepoLimits())->toBeFalse()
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
    $limited = publicRepoThreadIn($public);
    publicRepoRunFor($limited);

    $public->update(['github_visibility' => GitHubVisibility::Private]);
    $limited->update(['repo' => $private->slug, 'title' => 'Moved']);
    $limited->forceFill(['has_public_repo_limits' => false])->save();

    $unlimited = publicRepoThreadIn($private);
    publicRepoRunFor($unlimited);
    $unlimited->update(['repo' => $public->slug]);
    $public->update(['github_visibility' => GitHubVisibility::Public]);

    expect($limited->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($unlimited->fresh()->hasPublicRepoLimits())->toBeFalse()
        ->and($unlimited->fresh()->lostPrivateAccess())->toBeTrue();
});

it('gives a research sub-thread the limits of its parent, whatever repo it reads', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $private = Repository::factory()->create(['slug' => 'acme/closed']);

    $privateParent = publicRepoThreadIn($private, ['sandbox_container' => 'yak-parent']);
    $readsPublic = Thread::factory()->child($privateParent)->create(['kind' => ThreadKind::Research, 'repo' => $public->slug, 'sandbox_container' => 'yak-parent']);
    $limitedParent = publicRepoThreadIn($public, ['sandbox_container' => 'yak-limited']);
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
    $thread = publicRepoThreadIn($repository);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    publicRepoRunFor($thread);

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
    $thread = publicRepoThreadIn($repository, ['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread']);
    $run = publicRepoRunFor($thread, TurnState::Running);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($repository);

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->fresh()->sandbox_container)->toBe('yak-thread');
});

it('limits instead of stopping a thread that never ran, and leaves limited, closed, research and stopped threads alone', function (): void {
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $fresh = publicRepoThreadIn($repository);
    $closed = publicRepoThreadIn($repository, ['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    publicRepoRunFor($closed);
    $research = Thread::factory()->child(publicRepoThreadIn($repository))->create(['kind' => ThreadKind::Research]);
    publicRepoRunFor($research);
    $stopped = publicRepoThreadIn($repository, ['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()->subDay()]);
    publicRepoRunFor($stopped);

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
    $parent = publicRepoThreadIn($repository);
    publicRepoRunFor($parent);
    $child = Thread::factory()->child($parent)->create();
    publicRepoRunFor($child);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    app(StopThreadsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    expect($parent->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic);
});

it('lets a limited thread push', function (): void {
    $thread = publicRepoThreadIn(Repository::factory()->public()->create(['slug' => 'acme/open']));
    publicRepoRunFor($thread);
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
    $thread = publicRepoThreadIn($repository, ['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    publicRepoRunFor($thread);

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
    $thread = publicRepoThreadIn($repository, ['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic]);

    $notice = ThreadNoticeData::for($thread->fresh(), User::factory()->create());

    expect($notice['kind'])->toBe('repository_became_public')
        ->and($notice['body'])->toBe('acme/closed is public on GitHub now. This thread had private access, so Yak stopped it. Start a new thread to go on.');
});

/**
 * A thread that started on a private repo, with a running turn, on a repo that has become public since.
 *
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface, 3: User}
 */
function publicRepoLostAccessWorld(TurnState $state = TurnState::Running): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt', 'kill')->byDefault();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $thread = publicRepoThreadIn($repository, ['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'runner_state' => RunnerState::Busy]);
    $run = publicRepoRunFor($thread, $state);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    return [$thread->fresh(), $run, $fakes['commands'], User::factory()->create()];
}

it('sends no work to a runner of a thread that lost its private access', function (string $road): void {
    [$thread, $run, $commands, $user] = publicRepoLostAccessWorld($road === 'dispatch' ? TurnState::Pending : TurnState::Running);
    $commands->shouldReceive('turn', 'steer', 'startRunner')->never();
    $events = [];

    match ($road) {
        'steer' => app(ThreadTurns::class)->steer($thread, 'Hi', $user, null, source: 'thread'),
        'dispatch' => app(ThreadTurns::class)->dispatchTurn($thread, $run),
        'recovery' => app(RunnerRecovery::class)->recover($thread, $events),
        'continuation' => expect(fn () => app(RunnerRecovery::class)->sendContinuation($thread, $run))->toThrow(ThreadActionRefused::class),
    };

    expect(PendingSteeringMessage::query()->count())->toBe($road === 'steer' ? 1 : 0)
        ->and($run->fresh()->turn_state)->toBe(in_array($road, ['dispatch', 'recovery'], true) ? TurnState::Interrupted : $run->turn_state);
})->with(['steer', 'dispatch', 'recovery', 'continuation']);

it('stops a thread whose sandbox existed before its first run, instead of limiting it', function (): void {
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $thread = publicRepoThreadIn($repository, ['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread']);

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    $thread->update(['repo' => 'acme/closed', 'title' => 'Renamed']);
    $thread->update(['kind' => ThreadKind::Implement]);
    RepositoryBecamePublic::dispatch($repository);

    expect($thread->fresh()->hasPublicRepoLimits())->toBeFalse()
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic);
});

it('does not let a sandbox that exists take the limits of a repo it was not built for', function (): void {
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $thread = publicRepoThreadIn($private, ['sandbox_state' => ThreadSandboxState::Paused, 'sandbox_container' => 'yak-thread']);

    $thread->update(['repo' => $public->slug]);

    expect($thread->fresh()->hasPublicRepoLimits())->toBeFalse()->and($thread->fresh()->lostPrivateAccess())->toBeTrue();
});

it('starts the queued messages of a repo when its visibility becomes known as not public', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $user = User::factory()->create();
    $thread = publicRepoThreadIn($repository, ['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    publicRepoRunFor($thread);
    $repository->update(['github_visibility' => null]);
    $message = app(ThreadTurns::class)->steer($thread->fresh(), 'Later', $user, null, source: 'thread', isQueueOnly: true);
    $repository->update(['github_visibility' => GitHubVisibility::Internal]);

    RepositoryKnownNotPublic::dispatch($repository);

    expect(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeFalse()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(2);
});

it('takes the push right back from a stopped thread: the token file goes and the token ends at GitHub', function (): void {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    $world = (object) ['file' => null, 'removed' => 0, 'revoked' => [], 'minted' => 0];
    Http::fake(function (Request $request) use ($world) {
        if ($request->method() === 'DELETE') {
            $world->revoked[] = str_replace('Bearer ', '', $request->header('Authorization')[0]);

            return Http::response('', 204);
        }

        if (! str_ends_with($request->url(), '/access_tokens')) {
            return Http::response(['permissions' => ['contents' => 'write', 'metadata' => 'read']]);
        }

        $world->minted++;

        return Http::response(['token' => isset($request['repositories']) ? "{$request['permissions']['contents']}-{$world->minted}" : 'gh', 'repository_selection' => 'selected', 'repositories' => [['name' => 'app']], 'permissions' => $request['permissions']], 201);
    });
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ?string $stdin = null) use ($world) {
        if (end($command) === '/home/yak/.config/yak/git-token') {
            $command[0] === 'rm' ? $world->removed++ : $world->file = $stdin;
            $command[0] === 'rm' && $world->file = null;
        }

        return Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $thread = publicRepoThreadIn($repository, ['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    publicRepoRunFor($thread);
    app(ThreadGitHubCredentials::class)->ensureFresh($thread);
    expect($world->file)->toBe('write-1');

    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($repository);

    expect($world->removed)->toBe(1)
        ->and($world->revoked)->toBe(['write-1'])
        ->and($world->file)->toStartWith('read-');
});

it('finishes a stop on retry and goes on with the other threads when one stop throws', function (): void {
    $fakes = fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $first = publicRepoThreadIn($repository);
    $second = publicRepoThreadIn($repository);
    $firstRun = publicRepoRunFor($first, TurnState::Running);
    $secondRun = publicRepoRunFor($second, TurnState::Running);
    $failures = 1;
    $fakes['commands']->shouldReceive('interrupt')->andReturnUsing(function (Thread $thread) use (&$failures, $first): void {
        if ($thread->id === $first->id && $failures-- > 0) {
            throw new RuntimeException('The broker is away');
        }
    });
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    expect(fn () => app(StopThreadsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository)))->toThrow(RuntimeException::class)
        ->and($secondRun->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($first->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and($firstRun->fresh()->turn_state)->toBe(TurnState::Running);

    app(StopThreadsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    expect($firstRun->fresh()->turn_state)->toBe(TurnState::Interrupted);
});

it('takes the push right back again on retry from a thread that is blocked but still holds a push token', function (): void {
    fakeTurnCollaborators();
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    $thread = publicRepoThreadIn($repository, ['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()]);
    publicRepoRunFor($thread);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    $credentials = $this->mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('holdsPushRight')->andReturn(true);
    $credentials->shouldReceive('takePushRightBack')->once();

    app(StopThreadsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));
});

it('stops the running turn of a research sub-thread that works in the sandbox of a stopped thread', function (): void {
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt');
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $other = Repository::factory()->create(['slug' => 'acme/other']);
    $parent = publicRepoThreadIn($private, ['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-parent']);
    publicRepoRunFor($parent);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'repo' => $other->slug, 'sandbox_container' => 'yak-parent']);
    $childRun = publicRepoRunFor($child, TurnState::Running);

    $private->update(['github_visibility' => GitHubVisibility::Public]);
    RepositoryBecamePublic::dispatch($private);

    expect($childRun->fresh()->turn_state)->toBe(TurnState::Interrupted);
});
