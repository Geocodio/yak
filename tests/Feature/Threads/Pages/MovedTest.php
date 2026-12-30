<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\ThreadNoticeData;
use App\Http\Resources\ThreadOriginData;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);
    $this->user = User::factory()->create();
});

/** @return array{0: YakTask, 1: Thread} a failed Slack request in `web` and its thread */
function movableRequest(array $attributes = []): array
{
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'source' => 'slack', 'external_id' => 'C1-123', 'pr_url' => null, 'status' => TaskStatus::Failed, ...$attributes]);

    return [$task, Thread::query()->findOrFail($task->thread_id)];
}

it('closes the rerouted thread and continues the request in a new one, with a notice on the old page', function () {
    [$task, $old] = movableRequest();
    $old->forceFill(['title' => 'Route demo signups to marketing'])->save();
    $followUp = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'parent_task_id' => $task->id, 'thread_id' => $old->id, 'pr_url' => null]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $old->id]);

    $this->actingAs($this->user)->post(route('threads.move', $old), ['repo' => 'api'])->assertRedirect();

    $new = Thread::query()->findOrFail($task->fresh()->thread_id);
    expect($new->only('repo', 'title', 'continued_from_thread_id', 'source_reference'))->toBe(['repo' => 'api', 'title' => 'Route demo signups to marketing', 'continued_from_thread_id' => $old->id, 'source_reference' => $old->source_reference])
        ->and($new->isOpen())->toBeTrue()
        ->and($new->source)->toBe(ThreadSource::Slack)
        ->and($followUp->fresh()->thread_id)->toBe($new->id)
        ->and($run->fresh()->thread_id)->toBe($old->id)
        ->and($old->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($old->close_reason)->toBe('moved')
        ->and(ThreadOriginData::for($old)['source']['key'])->toBe('slack');

    $this->get("/threads/{$old->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('notice.kind', 'moved')
        ->where('notice.repo', 'api')
        ->where('notice.threadId', $new->public_id)
        ->where('notice.title', 'Moved to api'));
});

it('only attaches the repository to a request that has none yet', function () {
    [$task, $thread] = movableRequest(['repo' => Thread::UNKNOWN_REPOSITORY, 'status' => TaskStatus::AwaitingClarification]);

    $this->actingAs($this->user)->post(route('threads.move', $thread), ['repo' => 'api']);

    expect($task->fresh()->thread_id)->toBe($thread->id)
        ->and($thread->fresh()->repo)->toBe('api')
        ->and($thread->fresh()->isOpen())->toBeTrue()
        ->and(Thread::query()->count())->toBe(1);
});

it('moves into a thread that waits for a repository when the repository becomes unknown', function () {
    [$task, $old] = movableRequest();

    $new = app(ThreadFactory::class)->moved($old, $task, Thread::UNKNOWN_REPOSITORY);

    expect($new->hasRepository())->toBeFalse()
        ->and($new->continued_from_thread_id)->toBe($old->id)
        ->and($new->repositories()->count())->toBe(0)
        ->and($task->fresh()->thread_id)->toBe($new->id)
        ->and($old->fresh()->isOpen())->toBeFalse()
        ->and(ThreadNoticeData::for($old->fresh(), $this->user))->toMatchArray(['kind' => 'moved', 'repo' => null, 'title' => 'Moved: waiting for a repository']);
});

it('keeps a moved private thread private and tells nobody else where it went', function () {
    [$owner, $friend] = User::factory()->count(2)->create();
    [$task, $old] = movableRequest();
    $old->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id])->save();
    ThreadShare::query()->create(['thread_id' => $old->id, 'user_id' => $friend->id]);

    $new = app(ThreadFactory::class)->moved($old, $task, 'api');

    expect($new->visibility)->toBe(ThreadVisibility::Private)
        ->and($new->owner_user_id)->toBe($owner->id)
        ->and(ThreadShare::query()->where('thread_id', $new->id)->pluck('user_id')->all())->toBe([$friend->id]);

    // The old thread opens to the team again, the new one stays private: only its name and address are hidden.
    $old->forceFill(['visibility' => ThreadVisibility::Team])->save();

    expect(ThreadNoticeData::for($old->fresh(), $this->user))->toMatchArray(['kind' => 'moved', 'title' => 'Moved', 'repo' => null, 'threadId' => null, 'threadTitle' => null])
        ->and(ThreadNoticeData::for($old->fresh(), $friend)['threadId'])->toBe($new->public_id);

    $this->getJson(appThreadPath($old), phoneHeadersFor($this->user))->assertOk()
        ->assertJsonPath('notice.kind', 'moved')
        ->assertJsonPath('notice.threadId', null)
        ->assertJsonPath('notice.repo', null);
});

it('keeps the moved notice and reports it when the old sandbox cannot be closed', function () {
    [$task, $old] = movableRequest();
    $this->mock(ThreadCloser::class)->shouldReceive('close')->andThrow(new RuntimeException('busy'));
    Exceptions::fake();

    $new = app(ThreadFactory::class)->moved($old, $task, 'api');

    expect($old->fresh()->close_reason)->toBe('moved')
        ->and(ThreadNoticeData::for($old->fresh(), $this->user)['threadId'])->toBe($new->public_id);
    Exceptions::assertReported(RuntimeException::class);
});

it('shows no moved notice on a thread that /clear continued', function () {
    [$task, $old] = movableRequest();
    app(ThreadFactory::class)->continuing($old, $task);

    expect(ThreadNoticeData::for($old->fresh(), $this->user))->toBeNull();
});

it('refuses a move into a repository the person cannot open on GitHub', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'web')->sole(), RepositoryPermission::Write, $this->user);
    letOpen(Repository::query()->where('slug', 'api')->sole(), RepositoryPermission::Write, User::factory()->create());
    [$task, $old] = movableRequest();

    $this->actingAs($this->user)->post(route('threads.move', $old), ['repo' => 'api'])
        ->assertSessionHas('error', 'Repository not found or inactive.');

    expect($task->fresh()->repo)->toBe('web')
        ->and($task->fresh()->thread_id)->toBe($old->id);
});

it('refuses such a move without a signed-in request too', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'web')->sole(), RepositoryPermission::Write, $this->user);
    letOpen(Repository::query()->where('slug', 'api')->sole(), RepositoryPermission::Write, User::factory()->create());
    [$task] = movableRequest();

    expect(fn () => app(TaskActions::class)->reroute($task, 'api', $this->user->refresh()))
        ->toThrow(ValidationException::class, 'Repository not found or inactive.')
        ->and($task->fresh()->repo)->toBe('web');
});

it('stops the running turn before it moves the task', function () {
    [$old, $run] = runningTurnFor();
    $old->update(['repo' => 'web']);
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'thread_id' => $old->id, 'pr_url' => null, 'status' => TaskStatus::Running]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt')->once();
    $fakes['sandbox']->shouldReceive('destroy')->once();
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(null, 'sonnet'));

    $this->actingAs($this->user)->post(route('threads.move', $old), ['repo' => 'api'])->assertRedirect();

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($task->fresh()->thread_id)->not->toBe($old->id)
        ->and(ThreadTurns::activeTurn($old))->toBeNull();
});

it('refuses to move a task whose turn is still active after the stop', function () {
    [$old] = runningTurnFor();
    $old->update(['repo' => 'web']);
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'thread_id' => $old->id, 'pr_url' => null, 'status' => TaskStatus::Running]);
    $this->mock(ThreadTurns::class)->shouldReceive('stop')->once();

    $this->actingAs($this->user)->post(route('threads.move', $old), ['repo' => 'api']);

    expect($task->fresh()->repo)->toBe('web')
        ->and($task->fresh()->thread_id)->toBe($old->id)
        ->and($old->fresh()->isOpen())->toBeTrue()
        ->and(Thread::query()->count())->toBe(1);
});
