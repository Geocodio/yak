<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Http\Resources\ThreadWalkthroughData;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RecordThreadStatesJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\PullRequestBodyUpdater;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\TurnFinisher;
use App\Services\Threads\TurnResult;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    [$this->thread, $this->task] = threadWithTask();
    $this->thread->update(['branch' => 'yak/work']);
    ThreadRepository::factory()->withPullRequest(5)->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'role' => RepositoryRole::Primary]);
});

function tasksG7Tool(Thread $thread, string $tool, array $arguments = []): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', $tool, $arguments));
}

/** @return Collection<int, ThreadTurnMessage> the recordings that Yak started */
function tasksG7Recordings(Thread $thread): Collection
{
    return ThreadTurnMessage::query()->where('intent', 'record_walkthrough')->where('source', 'system')
        ->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))->get();
}

/** Asks for a recording and starts it, as the end of the turn with the pull request does. */
function tasksG7StartRecording(Thread $thread): TaskRun
{
    tasksG7Tool($thread, 'request_walkthrough', ['reason' => 'The page looks different']);
    app(WalkthroughTurn::class)->startAfterPullRequest($thread->refresh());

    return TaskRun::query()->where('thread_id', $thread->id)->sole();
}

/** A recording turn a person started, as the buttons and the request tool send it. */
function tasksG7PersonRecording(Thread $thread, ?string $result = null, string $intent = 'record_walkthrough'): TaskRun
{
    $run = TaskRun::factory()->create([
        'yak_task_id' => $thread->headTask()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed,
        'last_result_event' => $result === null ? null : ['is_error' => false, 'result' => $result],
    ]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Record a walkthrough', 'intent' => $intent, 'author_user_id' => User::factory()->create()->id]);

    return $run;
}

function tasksG7ExpectUnavailable(int $times = 1): void
{
    $updater = Mockery::mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setWalkthroughUnavailable')->times($times);
    app()->instance(PullRequestBodyUpdater::class, $updater);
}

it('does not tell the coding turn to record', function () {
    expect(YakPromptBuilder::systemPrompt($this->task, thread: new Thread))->toContain('VISUAL CAPTURE')
        ->toContain('Do not record a walkthrough')
        ->toContain('request_walkthrough')
        ->not->toContain('PHASE B')
        ->and(YakPromptBuilder::recordWalkthroughPrompt())->toContain('PHASE B')->toContain('yak-browser shoot');
});

it('starts one recording turn after the pull request opens, however often it is asked for', function () {
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    expect(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(0);

    tasksG7Tool($this->thread, 'request_walkthrough', ['reason' => 'The page looks different']);
    $startedAt = $this->thread->refresh()->walkthrough_requested_at;
    expect($startedAt)->not->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(0);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    tasksG7Tool($this->thread, 'request_walkthrough', ['reason' => 'Again']);

    $message = tasksG7Recordings($this->thread)->sole();
    expect($message->text)->toBe('Record a walkthrough')
        ->and($message->author_user_id)->toBeNull()
        ->and($message->taskRun->prompt)->toContain('PHASE B')
        ->and($this->thread->refresh()->walkthrough_requested_at->equalTo($startedAt))->toBeTrue();
});

it('lets a message from a person interrupt the recording, and answers it first', function () {
    $person = User::factory()->create();
    $recording = tasksG7StartRecording($this->thread);
    $recording->update(['turn_state' => TurnState::Running]);

    $result = app(ThreadMessageSender::class)->send($this->thread->refresh(), $person, new ThreadMessageInput('Please also rename the button', null, null, null, MessageDelivery::Steer, null));

    expect($result->status)->toBe('queued')
        ->and($recording->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->walkthrough_interruptions)->toBe(1)
        ->and($this->thread->queue_paused_reason)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(2)
        ->and(ThreadTurnMessage::query()->where('task_run_id', '!=', $recording->id)->where('author_user_id', $person->id)->exists())->toBeTrue();
});

it('starts the recording again after the request was answered', function () {
    tasksG7StartRecording($this->thread)->update(['turn_state' => TurnState::Interrupted]);
    Thread::query()->whereKey($this->thread->id)->update(['walkthrough_interruptions' => 1, 'lock_holder' => ThreadLockHolder::None->value]);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(tasksG7Recordings($this->thread))->toHaveCount(2);
});

it('waits while a request from a person waits', function () {
    tasksG7Tool($this->thread, 'request_walkthrough');
    PendingSteeringMessage::query()->create(['root_task_id' => $this->task->id, 'text' => 'One more thing', 'source' => 'thread', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Jane Cooper', 'uuid' => (string) Str::uuid()]);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(tasksG7Recordings($this->thread))->toHaveCount(0)->and($this->thread->refresh()->walkthrough_requested_at)->not->toBeNull();
});

it('gives up after two interruptions, and records again when asked anew', function () {
    tasksG7Tool($this->thread, 'request_walkthrough');
    $this->thread->refresh()->update(['walkthrough_interruptions' => 2]);
    tasksG7ExpectUnavailable();

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);

    expect(tasksG7Recordings($this->thread))->toHaveCount(0)->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();

    tasksG7StartRecording($this->thread);

    expect(tasksG7Recordings($this->thread))->toHaveCount(1);
});

it('says when no recording comes: a sub-thread without a pull request, or a part of a joint test', function () {
    $child = Thread::factory()->child($this->thread)->create();

    expect(tasksG7Tool($child, 'request_walkthrough')->content)->toContain('opens no pull request')
        ->and($child->refresh()->walkthrough_requested_at)->toBeNull();

    $plan = ThreadPlan::factory()->started()->create(['thread_id' => Thread::factory()->create()->id, 'needs_joint_test' => true]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'child_thread_id' => $this->thread->id]);
    $result = tasksG7Tool($this->thread, 'request_walkthrough');
    Thread::query()->whereKey($this->thread->id)->update(['walkthrough_requested_at' => now()]);
    tasksG7ExpectUnavailable();

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($result->content)->toContain('after the joint test')
        ->and(tasksG7Recordings($this->thread))->toHaveCount(0)
        ->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();
});

it('does not start a finished or failed recording again after the next turn', function (TurnState $end, int $unavailable) {
    tasksG7ExpectUnavailable($unavailable);
    $run = tasksG7StartRecording($this->thread);
    $run->update(['turn_state' => $end]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($this->thread->refresh()->walkthrough_requested_at)->toBeNull()->and(tasksG7Recordings($this->thread))->toHaveCount(1);
})->with([
    'completed without a capture' => [TurnState::Completed, 1],
    'failed' => [TurnState::Failed, 1],
    'stopped by a guard' => [TurnState::StoppedByGuard, 1],
]);

it('gives up on a recording that ends with an open question and no capture', function () {
    $run = tasksG7StartRecording($this->thread);
    $run->update(['turn_state' => TurnState::Completed]);
    $this->thread->update(['open_questions' => ['Should archived options show the note?']]);
    tasksG7ExpectUnavailable();

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());
    Thread::query()->whereKey($this->thread->id)->update(['lock_holder' => ThreadLockHolder::None->value]);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($this->thread->refresh()->walkthrough_requested_at)->toBeNull()
        ->and(tasksG7Recordings($this->thread))->toHaveCount(1);
});

it('starts with an empty list of checks, shows only its own to the page and clears it at the end', function () {
    tasksG7ExpectUnavailable();
    $this->thread->update(['steps' => [['title' => 'Edit the form', 'state' => 'done']]]);
    $run = tasksG7StartRecording($this->thread);
    $run->update(['turn_state' => TurnState::Running, 'started_at' => now()->subSeconds(90)]);

    expect($this->thread->refresh()->steps)->toBeNull()
        ->and(ThreadWalkthroughData::for($this->thread)['recordingSteps'])->toBe([]);

    $steps = [['title' => 'The note shows on hover (fixed)', 'state' => 'done'], ['title' => 'Film the walkthrough', 'state' => 'active']];
    tasksG7Tool($this->thread, 'update_steps', ['steps' => $steps]);
    $data = ThreadWalkthroughData::for($this->thread->refresh());

    expect($data['isRecording'])->toBeTrue()
        ->and($data['recordingSteps'])->toBe($steps)
        ->and(CarbonImmutable::parse($data['recordingStartedAt'])->diffInSeconds(now(), true))->toBeGreaterThan(80)->toBeLessThan(100);

    $run->update(['turn_state' => TurnState::Completed]);
    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect($this->thread->refresh()->steps)->toBeNull();
});

it('counts a recording whose checks still fail as a failed request', function (string $result, bool $hasFailed) {
    tasksG7ExpectUnavailable();
    $run = tasksG7StartRecording($this->thread);
    $run->update(['turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'result' => $result]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    $run->refresh();
    expect(WalkthroughTurn::hasFailedChecks($run))->toBe($hasFailed)
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $run))->toBe($hasFailed)
        ->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();
})->with([
    'failed' => ["The note still hides.\n\nVisual capture: failed, archived options show no note", true],
    'skipped' => ["Nothing to film.\n\nVisual capture: skipped, docs only", false],
]);

it('lets a recording a person started clear its checks and end on the failed line', function () {
    $run = tasksG7PersonRecording($this->thread, "Still broken.\n\n**Visual capture: failed, the note is missing**");
    $this->thread->update(['steps' => [['title' => 'Check', 'state' => 'active']]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect(WalkthroughTurn::hasFailedChecks($run->refresh()))->toBeTrue()
        ->and($this->thread->refresh()->steps)->toBeNull();
});

it('opens the pull request of "Record walkthrough & open PR" only when the checks passed', function () {
    $this->task->update(['pr_url' => null, 'branch_name' => 'yak/work']);
    $run = tasksG7PersonRecording($this->thread, 'Visual capture: failed, broken', 'record_walkthrough_and_open_pr');

    app(ThreadArtifacts::class)->openPullRequestIfRequested($this->thread->refresh(), $run->refresh());

    Queue::assertNotPushed(CreatePullRequestJob::class);
    // The finisher still reads the run as a success.
    expect(TurnResult::toAgentRunResult($run->refresh())->isError)->toBeFalse();

    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: done (real flow)']]);
    app(ThreadArtifacts::class)->openPullRequestIfRequested($this->thread->refresh(), $run->refresh());

    Queue::assertPushed(CreatePullRequestJob::class);
});

it('queues one thread state pass when it marks failed checks, and writes no error line', function () {
    Cache::lock(UniqueLock::getKey(new RecordThreadStatesJob($this->thread->id)))->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);
    $run = tasksG7PersonRecording($this->thread, 'Visual capture: failed, broken');

    app(WalkthroughTurn::class)->markChecksFailed($run->refresh());
    app(WalkthroughTurn::class)->markChecksFailed($run->refresh());

    Bus::assertDispatchedTimes(RecordThreadStatesJob::class, 1);
    expect($run->refresh()->last_result_event['is_error'])->toBeFalse()
        ->and($run->endedInError())->toBeFalse()
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $run))->toBeTrue();
});

it('leaves the checks of a turn that already started alone', function () {
    $run = tasksG7PersonRecording($this->thread);
    TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    $this->thread->update(['steps' => [['title' => 'Its own check', 'state' => 'active']]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect($this->thread->refresh()->steps)->not->toBeNull();
});

it('clears the checks of a recording that was interrupted', function () {
    $run = tasksG7PersonRecording($this->thread);
    $run->update(['turn_state' => TurnState::Running]);
    $this->thread->update(['steps' => [['title' => 'A check', 'state' => 'active']]]);
    $events = [];

    app(TurnFinisher::class)->finish($this->thread->refresh(), $run, TurnState::Interrupted, $events);
    app(TurnFinisher::class)->dispatch($events);

    expect($this->thread->refresh()->steps)->toBeNull();
});
