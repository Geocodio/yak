<?php

use App\Enums\GitHubVisibility;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\StackData;
use App\Jobs\StartChildThreadJob;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

function stackLifeChild(Thread $parent, ThreadKind $kind = ThreadKind::Implement, ?User $actor = null, ?string $repo = null): Thread
{
    return app(ChildSpawner::class)->spawn($parent, 'helper', 'Find every caller of the widget.', $kind, null, repo: $repo, actor: $actor);
}

function stackLifeStart(Thread $child): void
{
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));
}

function stackLifeRuns(Thread $child): int
{
    return TaskRun::query()->where('thread_id', $child->id)->count();
}

/** A sub-thread of a person whose first start failed for good. */
function stackLifeFailedStart(User $owner): Thread
{
    $child = stackLifeChild(stackLifeParent(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]));
    $child->forceFill(['queued_for_slot_at' => now(), 'start_requested_at' => now()])->save();
    (new StartChildThreadJob($child->id))->failed(new RuntimeException('git checkout failed (exit 1)'));

    return $child->refresh();
}

it('starts the first turn once with the brief in its wrapping, as the person who added it', function () {
    $actor = User::factory()->create(['name' => 'Test Person']);
    $child = stackLifeChild(stackLifeParent(), actor: $actor);
    $child->forceFill(['start_requested_at' => now()])->save();

    stackLifeStart($child);
    stackLifeStart($child);

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();
    $commands = app(BrokerStreams::class)->commands("threads:{$child->id}");

    expect($run->prompt)->toContain('sub-thread named "helper"')
        ->toContain('Ship the widget')
        ->toContain('The person who asked for this work is Test Person.')
        ->toContain('cannot approve anything on a person')
        ->toContain('Your branch gets no pull request: your parent merges it.')
        ->toContain('Find every caller of the widget.')
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($run->driver_user_id)->toBe($actor->id)
        ->and(array_column($commands, 'type'))->toBe(['start_runner', 'turn'])
        ->and($commands[0]['cwd'])->toBe('/workspace')
        ->and($child->fresh()->append_system_prompt)->not->toBeEmpty()
        ->and($child->fresh()->start_requested_at)->toBeNull();
});

it('starts a research sub-thread in a folder of its own inside the sandbox of its parent', function () {
    $child = stackLifeChild(stackLifeParent(), ThreadKind::Research);

    stackLifeStart($child);

    $commands = app(BrokerStreams::class)->commands("threads:{$child->id}");

    expect($child->fresh()->sharesParentSandbox())->toBeTrue()
        ->and($commands[0]['cwd'])->toBe('/home/yak/research/helper')
        ->and($commands[0]['container'])->toBe('yak-thread-parent')
        ->and(TaskRun::query()->where('thread_id', $child->id)->sole()->prompt)->toContain('This is read-only work');
});

it('starts nothing for a sub-thread that is closed or whose stack stopped', function (string $why) {
    $parent = stackLifeParent();
    $child = stackLifeChild($parent);
    $why === 'closed' ? $child->update(['status' => 'closed']) : $parent->update(['stack_stopped_at' => now()]);
    $child->forceFill(['start_requested_at' => now()])->save();

    stackLifeStart($child);

    expect(stackLifeRuns($child))->toBe(0)
        ->and($child->fresh()->start_requested_at)->toBeNull();
})->with(['closed', 'stopped']);

it('leaves a sub-thread alone while another worker holds its start', function () {
    $child = stackLifeChild(stackLifeParent());
    $claim = Cache::lock("child-start:{$child->id}", 60);
    $claim->get();

    app(ChildSpawner::class)->start($child);
    expect(stackLifeRuns($child))->toBe(0);

    $claim->release();
    app(ChildSpawner::class)->start($child->fresh());
    expect(stackLifeRuns($child))->toBe(1);
});

it('keeps a sub-thread without a free place queued since the first time, and ends the job', function () {
    $parent = stackLifeParent(['child_awake_limit' => 1]);
    Thread::factory()->child($parent)->create(['sandbox_state' => 'running']);
    $child = stackLifeChild($parent);
    $since = now()->subHour();
    $child->forceFill(['start_requested_at' => now(), 'queued_for_slot_at' => $since])->save();
    $job = Mockery::mock(StartChildThreadJob::class, [$child->id])->makePartial();
    $job->shouldNotReceive('release');

    $job->handle(app(ChildSpawner::class));

    expect($child->fresh()->start_requested_at)->toBeNull()
        ->and($child->fresh()->queued_for_slot_at->equalTo($since))->toBeTrue()
        ->and(stackLifeRuns($child))->toBe(0);
});

it('queues a sub-thread whose thread is busy', function () {
    $child = stackLifeChild(stackLifeParent());
    $spawner = $this->mock(ChildSpawner::class);
    $spawner->shouldReceive('start')->once()->andThrow(new ThreadBusy);
    $spawner->shouldReceive('finishStartRequest')->once();

    stackLifeStart($child);

    expect($child->fresh()->queued_for_slot_at)->not->toBeNull();
});

it('says that a sub-thread could not start and lets a person start it again', function () {
    $owner = User::factory()->create();
    $push = $this->mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn (PushEvent $event, Thread $thread, array $people, string $body): bool => $body === 'The sub-thread could not start. Open it to try again.');
    $push->shouldReceive('send')->andReturn(0);
    $child = stackLifeFailedStart($owner);
    $parent = Thread::query()->findOrFail($child->parent_thread_id);
    $stackChild = fn (): array => collect(StackData::for($parent, $owner)['children'])->firstWhere('id', $child->public_id);
    $board = fn (): array => SubThreadState::for(Thread::query()->whereKey($child->id)->get(), $owner)[$child->id];
    $mainRow = fn (): array => collect([...($list = ThreadList::for($owner))['needsYou'], ...$list['threads']])->firstWhere('id', $parent->public_id);

    expect($child->queued_for_slot_at)->toBeNull()
        ->and($child->start_requested_at)->toBeNull()
        ->and($child->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
        ->and(StackListing::state($child))->toBe('failed')
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->value('text'))->toContain('could not start')->toContain('git checkout failed (exit 1)')
        ->and($stackChild())->state->toBe('failed')->startFailedAt->not->toBeNull()
        ->and($board())->toMatchArray(['state' => 'failed', 'text' => 'Could not start'])
        ->and($mainRow()['needsYouLabel'])->toBe('Could not start: Helper');

    Queue::fake();
    $this->actingAs($owner)->post(route('threads.restore.retry', $child))->assertSessionHasNoErrors();

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    expect($stackChild())->state->toBe('starting')->startFailedAt->toBeNull()
        ->and($board())->toMatchArray(['state' => 'starting', 'text' => 'Starting'])
        ->and($mainRow()['needsYouLabel'])->toBeNull();

    stackLifeStart($child);
    expect(stackLifeRuns($child))->toBe(1);
});

it('starts a failed sub-thread from the preview card instead of only building its sandbox', function () {
    $owner = User::factory()->create();
    $child = stackLifeFailedStart($owner);
    Queue::fake();
    $status = fn () => $this->actingAs($owner)->getJson(route('threads.preview.status', $child));

    $status()->assertJsonPath('state', 'create_failed');
    $this->actingAs($owner)->postJson(route('threads.preview.restore', $child))->assertStatus(202);

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    Queue::assertNotPushed(RestoreThreadPreviewJob::class);
    $status()->assertJsonPath('state', 'not_created');
});

it('starts a sub-thread again whose failed start left no block', function () {
    $owner = User::factory()->create();
    $child = stackLifeChild(stackLifeParent(['owner_user_id' => $owner->id]));
    app(ChildOutcomeRecorder::class)->recordStartFailed($child, 'Instance already exists');
    expect(StackListing::state($child->fresh()))->toBe('failed');
    Queue::fake();

    $this->actingAs($owner)->post(route('threads.restore.retry', $child))->assertSessionHasNoErrors();

    Queue::assertPushed(StartChildThreadJob::class);
});

it('offers no new start for a sub-thread that another reason holds, or that had a turn', function (ThreadBlockReason $reason, bool $hasRun) {
    $child = Thread::factory()->child()->create(['blocked_reason' => $reason, 'blocked_at' => now()]);
    $hasRun && TaskRun::factory()->create(['thread_id' => $child->id]);

    expect(SubThreadState::failedStarts(collect([$child]), StackListing::states(collect([$child]))))->toBe([]);
})->with([
    'the repository became public' => [ThreadBlockReason::RepositoryBecamePublic, false],
    'its restore failed after a turn' => [ThreadBlockReason::RestoreFailed, true],
]);

it('lets a sub-thread wait while the visibility is unknown, and starts it once the repository is known private', function (ThreadKind $kind) {
    $parent = stackLifeParent();
    $child = stackLifeChild($parent, $kind);
    $repository = Repository::query()->where('slug', 'acme/widgets')->sole();
    $repository->update(['github_visibility' => null]);

    stackLifeStart($child);

    expect($child->fresh()->queued_for_slot_at)->not->toBeNull()
        ->and($child->fresh()->blocked_reason)->toBeNull()
        ->and($child->fresh()->sandbox_container)->toBeNull()
        ->and(StackThreadMessage::query()->exists())->toBeFalse()
        ->and(stackLifeRuns($child))->toBe(0);

    $repository->update(['github_visibility' => GitHubVisibility::Private]);
    Queue::fake();
    app(ChildAwakeLimit::class)->startAllQueued();
    Queue::assertPushed(StartChildThreadJob::class, 1);
    stackLifeStart($child);

    expect(stackLifeRuns($child))->toBe(1)->and($child->fresh()->queued_for_slot_at)->toBeNull();
})->with([ThreadKind::Implement, ThreadKind::Research]);

it('blocks a sub-thread once whose repository became public, and never starts it', function () {
    $child = stackLifeChild(stackLifeParent());
    $repository = Repository::query()->where('slug', 'acme/widgets')->sole();
    $repository->update(['github_visibility' => null]);
    stackLifeStart($child);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    Queue::fake();

    app(ChildAwakeLimit::class)->startAllQueued();
    Queue::assertPushed(StartChildThreadJob::class, 1);
    stackLifeStart($child->fresh());

    Queue::fake();
    app(ChildAwakeLimit::class)->startAllQueued();
    Queue::assertNothingPushed();
    stackLifeStart($child->fresh());

    expect($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Failure)->count())->toBe(1)
        ->and($child->fresh()->sandbox_container)->toBeNull()
        ->and(stackLifeRuns($child))->toBe(0);
});

it('gives no sandbox to a sub-thread of a public thread that sits in another repository', function () {
    Repository::factory()->public()->create(['slug' => 'acme/widgets']);
    $parent = stackLifeParent();
    Repository::factory()->create(['slug' => 'acme/website']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/website']);

    app(ChildSpawner::class)->start($child);

    expect($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositoryBecamePublic)
        ->and($child->fresh()->sandbox_container)->toBeNull()
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->sole()->text)->toContain(RepositoryMix::SUB_THREADS_STAY)
        ->and(stackLifeRuns($child))->toBe(0);
});

it('starts a sub-thread of another private repository although the parent repository became public', function () {
    stackLifeOpenRepositoryAccess();
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    $parent = stackLifeParent();
    Repository::factory()->create(['slug' => 'acme/website']);
    $child = stackLifeChild($parent, repo: 'acme/website');
    Repository::query()->where('slug', 'acme/widgets')->update(['github_visibility' => GitHubVisibility::Public]);

    app(ChildSpawner::class)->start($child);

    expect($child->fresh()->blocked_reason)->toBeNull();
});

it('gives a public sub-thread of a private thread its brief without any name of the private work', function () {
    stackLifeOpenRepositoryAccess();
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    $actor = User::factory()->create(['name' => 'Test Person']);
    $parent = stackLifeParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $actor->id]);
    Repository::factory()->public()->create(['slug' => 'acme/website']);
    $child = stackLifeChild($parent, ThreadKind::Implement, $actor, 'acme/website');

    expect(PublicTextCheck::query()->where('to_thread_id', $child->id)->where('from_thread_id', $parent->id)->count())->toBe(1);

    app(ChildSpawner::class)->start($child);

    expect(TaskRun::query()->where('thread_id', $child->id)->sole()->prompt)
        ->toContain('You work on one part of a bigger job.')
        ->toContain('Find every caller of the widget.')
        ->not->toContain('Ship the widget')
        ->not->toContain('sub-thread named')
        ->not->toContain('Test Person');
});

it('answers 404 to a stranger who tries to start a failed private sub-thread again', function (string $route) {
    $owner = User::factory()->create();
    $parent = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($parent)->create(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    Queue::fake();

    $this->actingAs(User::factory()->create())->postJson(route($route, $child))->assertNotFound();

    Queue::assertNotPushed(StartChildThreadJob::class);
})->with(['threads.restore.retry', 'threads.preview.restore']);
