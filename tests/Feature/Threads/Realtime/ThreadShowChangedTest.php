<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\QueuePauseReason;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\FlushSteeringMessagesJob;
use App\Models\CoOwnerRequest;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\EarlyWarningState;
use App\Services\FollowUpTaskFactory;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $this->withoutVite();
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    Event::fake([ThreadEventBroadcast::class]);
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $this->user = User::factory()->create();
});

/**
 * The thread events published since the callback started, as their data.
 *
 * @return list<array<string, mixed>>
 */
function threadEventsDuring(Thread $thread, Closure $change): array
{
    $before = Event::dispatched(ThreadEventBroadcast::class)->count();
    $change();

    return Event::dispatched(ThreadEventBroadcast::class)->slice($before)->map(fn (array $arguments): ThreadEventBroadcast => $arguments[0])
        ->filter(fn (ThreadEventBroadcast $event): bool => $event->type === 'thread' && $event->threadId === $thread->id)
        ->map(fn (ThreadEventBroadcast $event): array => $event->data)->values()->all();
}

function expectShowChanged(Thread $thread, Closure $change): void
{
    $keyBefore = ThreadShowChanged::key($thread->id);
    $events = threadEventsDuring($thread, $change);
    $keyAfter = ThreadShowChanged::key($thread->id);

    expect($keyAfter)->not->toBe($keyBefore)
        ->and($events)->not->toBe([])
        ->and(end($events)['showKey'])->toBe($keyAfter);
}

function showChangedTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null, ...$attributes]);
}

it('publishes the thread state when a session saves a new slash command list', function () {
    $task = showChangedTask();
    $thread = Thread::findOrFail($task->thread_id);
    $line = ['type' => 'runner', 'event' => 'commands', 'commands' => [['name' => 'greet', 'description' => 'Say hello', 'builtin' => false]], 'skills' => ['greet'], 'terminal' => []];

    expectShowChanged($thread, function () use ($thread, $line) {
        $this->travel(1)->seconds();
        app(SlashCommands::class)->capture($thread, $line);
    });
});

it('publishes the thread state when a co-owner request is decided', function () {
    $task = showChangedTask(['status' => TaskStatus::AwaitingCoOwner]);
    $thread = Thread::findOrFail($task->thread_id);
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id]);

    expectShowChanged($thread, fn () => $request->update(['status' => CoOwnerRequestStatus::Approved]));
});

it('publishes the thread state when a co-owner request is created', function () {
    $task = showChangedTask(['status' => TaskStatus::AwaitingCoOwner]);
    $thread = Thread::findOrFail($task->thread_id);

    expectShowChanged($thread, fn () => CoOwnerRequest::factory()->create(['task_id' => $task->id]));
});

it('publishes the thread state when the early warning is answered', function () {
    $task = showChangedTask(['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $thread = Thread::findOrFail($task->thread_id);

    expectShowChanged($thread, fn () => app(EarlyWarningState::class)->declined($task));
});

it('publishes the thread state when a repository is answered', function () {
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['web'], 'started_by_user_id' => $this->user->id]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);

    expectShowChanged($thread, fn () => $this->actingAs($this->user)->post(route('threads.repository-answer.store', $thread), ['repo' => 'web'])->assertRedirect());
});

it('publishes the thread state on a retry, a cancel and a stop', function () {
    $failed = showChangedTask(['status' => TaskStatus::Failed, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);
    $thread = Thread::findOrFail($failed->thread_id);

    expectShowChanged($thread, fn () => $this->actingAs($this->user)->post(route('threads.retry', $thread))->assertRedirect());

    $running = showChangedTask(['status' => TaskStatus::Running]);
    $runningThread = Thread::findOrFail($running->thread_id);

    expectShowChanged($runningThread, fn () => $this->actingAs($this->user)->post(route('threads.cancel', $runningThread))->assertRedirect());

    $stopping = showChangedTask(['status' => TaskStatus::Running]);
    $stoppingThread = Thread::findOrFail($stopping->thread_id);

    expectShowChanged($stoppingThread, fn () => $stopping->update(['status' => TaskStatus::Failed, 'stop_kind' => StopKind::NeedsYou, 'stop_summary' => 'Needs a decision.']));
});

it('keeps the key the same for an unrelated change', function () {
    $task = showChangedTask(['status' => TaskStatus::Running]);
    $thread = Thread::findOrFail($task->thread_id);
    $before = ThreadShowChanged::key($thread->id);

    $task->update(['num_turns' => 3]);

    expect(ThreadShowChanged::key($thread->id))->toBe($before);
});

it('turns a refused thread action into a redirect back with the error, only on thread routes', function () {
    Route::middleware('web')->post('/thread-refusal-test/threads', fn () => throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'Closed.'))->name('threads.refusal-test');
    Route::middleware('web')->post('/thread-refusal-test/other', fn () => throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'Closed.'))->name('other.refusal-test');

    $this->actingAs($this->user)->from('/somewhere')->post('/thread-refusal-test/threads')
        ->assertRedirect('/somewhere')
        ->assertSessionHas('error', 'Closed.');

    $this->actingAs($this->user)->from('/somewhere')->post('/thread-refusal-test/other')
        ->assertStatus(500)
        ->assertSessionMissing('error');
});

it('publishes the thread state when a queued message is queued, edited and withdrawn', function () {
    [$thread, $run] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $author = User::factory()->create();
    $thread->forceFill(['model' => 'sonnet', 'owner_user_id' => $author->id, 'created_by_user_id' => $author->id])->save();
    $message = null;

    expectShowChanged($thread, function () use ($thread, $author, &$message) {
        $message = app(ThreadTurns::class)->steer($thread, 'Then update the docs', $author, null, source: 'thread', isQueueOnly: true);
    });
    expectShowChanged($thread, fn () => $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'Then the README'])->assertRedirect());
    expectShowChanged($thread, fn () => $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect());
});

it('publishes the thread state when a message is queued from a channel and when it is delivered', function () {
    [$thread] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    expectShowChanged($thread, fn () => PendingSteeringMessage::queueFor($task, 'from slack', 'slack'));
    PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push', 'ci');
    expectShowChanged($thread, fn () => PendingSteeringMessage::drainFor($task));
});

it('publishes the thread state when the flush job hands channel replies to a follow-up', function () {
    $task = showChangedTask(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/o/r/pull/1']);
    $thread = Thread::findOrFail($task->thread_id);
    PendingSteeringMessage::queueFor($task, 'from linear', 'linear');

    expectShowChanged($thread, fn () => (new FlushSteeringMessagesJob($task->id))->handle(app(FollowUpTaskFactory::class)));
    expect(PendingSteeringMessage::query()->count())->toBe(0);
});

it('changes the show key of a shared thread when the queue pauses, is reordered, or a new run starts', function () {
    $task = showChangedTask(['status' => TaskStatus::Running]);
    $thread = Thread::findOrFail($task->thread_id);
    $jonas = User::factory()->create();
    app(ThreadParticipants::class)->record($thread, $this->user);
    app(ThreadParticipants::class)->record($thread, $jonas);
    $first = PendingSteeringMessage::queueFor($task, 'Rename the helper', 'thread', authorUserId: $jonas->id);
    $second = PendingSteeringMessage::queueFor($task, 'Update the readme', 'thread', authorUserId: $jonas->id);
    $keys = [ThreadShowChanged::key($thread->id)];

    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_by_user_id' => $jonas->id, 'queue_paused_at' => now()])->save();
    $keys[] = ThreadShowChanged::key($thread->id);

    $first->forceFill(['position' => 2])->saveQuietly();
    $second->forceFill(['position' => 1])->saveQuietly();
    $keys[] = ThreadShowChanged::key($thread->id);

    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    $keys[] = ThreadShowChanged::key($thread->id);

    expect(array_unique($keys))->toHaveCount(4);
});

it('publishes one thread state per turn start and reads no run for the key of a thread with one person', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    [$thread, $task] = threadWithTask();

    $events = threadEventsDuring($thread, fn () => app(ThreadTurns::class)->start($task, 'Add the export', $this->user, null));

    DB::flushQueryLog();
    DB::enableQueryLog();
    ThreadShowChanged::key($thread->id);
    $runQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'task_runs') && str_contains($query, 'max('))->values()->all();
    DB::disableQueryLog();

    expect(array_values(array_filter($events, fn (array $data): bool => isset($data['showKey']))))->toHaveCount(1)
        ->and($runQueries)->toBe([]);
});

it('changes the key and publishes the thread state when the page revision is bumped', function () {
    $thread = Thread::factory()->create();

    expectShowChanged($thread, fn () => ThreadPageRevision::bump($thread->id));

    expect($thread->refresh()->page_revision)->toBe(1);

    $child = Thread::factory()->create(['root_thread_id' => $thread->id]);

    // The main thread shows its sub-threads, so a change of one reaches its page too.
    expect(threadEventsDuring($thread, fn () => ThreadPageRevision::bump($child->id)))->toHaveCount(1);
});
