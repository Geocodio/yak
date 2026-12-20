<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\YakToolCall;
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
use App\Models\YakTask;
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

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    [$this->thread, $this->task] = threadWithTask();
    $this->thread->update(['branch' => 'yak/work']);
    ThreadRepository::factory()->withPullRequest(5)->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'role' => RepositoryRole::Primary]);
});

function requestWalkthrough(Thread $thread): void
{
    app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'request_walkthrough', ['reason' => 'The page looks different']));
}

function recordingRuns(Thread $thread): Collection
{
    return ThreadTurnMessage::query()->where('intent', 'record_walkthrough')->where('source', 'system')
        ->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))->get();
}

it('the coding turn is not told to record', function () {
    $task = YakTask::factory()->pending()->create();

    $prompt = YakPromptBuilder::systemPrompt($task, thread: new Thread);

    expect($prompt)->toContain('VISUAL CAPTURE')
        ->toContain('Do not record a walkthrough')
        ->toContain('request_walkthrough')
        ->not->toContain('PHASE B');
    expect(YakPromptBuilder::recordWalkthroughPrompt())->toContain('PHASE B')->toContain('yak-browser shoot');
});

it('request_walkthrough starts a recording turn after the pull request opens', function () {
    requestWalkthrough($this->thread);

    expect($this->thread->refresh()->walkthrough_requested_at)->not->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(0);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    $message = recordingRuns($this->thread)->sole();
    expect($message->text)->toBe('Record a walkthrough')
        ->and($message->author_user_id)->toBeNull()
        ->and($message->taskRun->prompt)->toContain('PHASE B');
});

it('a thread that never asked for a walkthrough records nothing when its pull request opens', function () {
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);

    expect(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(0);
});

it('asking twice records once', function () {
    requestWalkthrough($this->thread);
    $startedAt = $this->thread->refresh()->walkthrough_requested_at;

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    requestWalkthrough($this->thread);

    expect(recordingRuns($this->thread))->toHaveCount(1)->and($this->thread->refresh()->walkthrough_requested_at->equalTo($startedAt))->toBeTrue();
});

it('a message from a person interrupts the recording and is answered first', function () {
    $person = User::factory()->create();
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    $recording = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $recording->update(['turn_state' => TurnState::Running]);

    $result = app(ThreadMessageSender::class)->send($this->thread->refresh(), $person, new ThreadMessageInput('Please also rename the button', null, null, null, MessageDelivery::Steer, null));

    expect($result->status)->toBe('queued')
        ->and($recording->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->walkthrough_interruptions)->toBe(1)
        ->and($this->thread->queue_paused_reason)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(2)
        ->and(ThreadTurnMessage::query()->where('task_run_id', '!=', $recording->id)->where('author_user_id', $person->id)->exists())->toBeTrue();
});

it('the recording starts again after the request was answered', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    TaskRun::query()->where('thread_id', $this->thread->id)->update(['turn_state' => TurnState::Interrupted]);
    Thread::query()->whereKey($this->thread->id)->update(['walkthrough_interruptions' => 1, 'lock_holder' => ThreadLockHolder::None->value]);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(recordingRuns($this->thread))->toHaveCount(2);
});

it('the recording waits while a request from a person waits', function () {
    requestWalkthrough($this->thread);
    PendingSteeringMessage::query()->create(['root_task_id' => $this->task->id, 'text' => 'One more thing', 'source' => 'thread', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Jane Cooper', 'uuid' => (string) Str::uuid()]);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(recordingRuns($this->thread))->toHaveCount(0);
});

it('after two interruptions the recording gives up', function () {
    requestWalkthrough($this->thread);
    $this->thread->update(['walkthrough_interruptions' => 2]);
    $updater = Mockery::mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setWalkthroughUnavailable')->once();
    app()->instance(PullRequestBodyUpdater::class, $updater);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(recordingRuns($this->thread))->toHaveCount(0)->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();
});

it('a new request records again after an earlier one gave up', function () {
    $this->thread->update(['walkthrough_interruptions' => 2]);

    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect(recordingRuns($this->thread))->toHaveCount(1);
});

it('says so when a sub-thread that opens no pull request asks for a recording', function () {
    $child = Thread::factory()->child($this->thread)->create();

    $result = app(YakToolRouter::class)->handle($child, new YakToolCall('c1', 'request_walkthrough', []));

    expect($result->content)->toContain('opens no pull request')->and($child->refresh()->walkthrough_requested_at)->toBeNull();
});

it('a part of a joint test does not record', function () {
    $parent = Thread::factory()->create();
    $plan = ThreadPlan::factory()->started()->create(['thread_id' => $parent->id, 'needs_joint_test' => true]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'child_thread_id' => $this->thread->id]);
    $result = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('call-1', 'request_walkthrough', []));
    Thread::query()->whereKey($this->thread->id)->update(['walkthrough_requested_at' => now()]);

    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($result->content)->toContain('after the joint test')->and(recordingRuns($this->thread))->toHaveCount(0);
});

it('a finished recording is not started again', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Completed]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($this->thread->refresh()->walkthrough_requested_at)->toBeNull()->and(recordingRuns($this->thread))->toHaveCount(1);
});

it('a recording that failed is not started again after the next turn', function () {
    $updater = Mockery::mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setWalkthroughUnavailable')->once();
    app()->instance(PullRequestBodyUpdater::class, $updater);
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Failed]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($this->thread->refresh()->walkthrough_requested_at)->toBeNull()->and(recordingRuns($this->thread))->toHaveCount(1);
});

it('a recording starts with an empty list of checks and shows only its own to the page', function () {
    $this->thread->update(['steps' => [['title' => 'Edit the form', 'state' => 'done']]]);
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Running, 'started_at' => now()->subSeconds(90)]);

    expect($this->thread->refresh()->steps)->toBeNull()
        ->and(ThreadWalkthroughData::for($this->thread)['recordingSteps'])->toBe([]);

    app(YakToolRouter::class)->handle($this->thread, new YakToolCall('call-2', 'update_steps', ['steps' => [
        ['title' => 'The note shows on hover (fixed)', 'state' => 'done'],
        ['title' => 'Film the walkthrough', 'state' => 'active'],
    ]]));

    $data = ThreadWalkthroughData::for($this->thread->refresh());

    expect($data['isRecording'])->toBeTrue()
        ->and($data['recordingSteps'])->toBe([['title' => 'The note shows on hover (fixed)', 'state' => 'done'], ['title' => 'Film the walkthrough', 'state' => 'active']])
        ->and(CarbonImmutable::parse($data['recordingStartedAt'])->diffInSeconds(now(), true))->toBeGreaterThan(80)->toBeLessThan(100);
});

it('a finished recording clears its checks', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Completed]);
    $this->thread->update(['steps' => [['title' => 'Film the walkthrough', 'state' => 'done']]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect($this->thread->refresh()->steps)->toBeNull();
});

it('a recording whose checks still fail ends as a failed request and the pull request says no video comes', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'result' => "The note still hides for archived options.\n\nVisual capture: failed — archived options show no note"]]);
    $updater = Mockery::mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setWalkthroughUnavailable')->once();
    app()->instance(PullRequestBodyUpdater::class, $updater);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    $run->refresh();
    expect(WalkthroughTurn::hasFailedChecks($run))->toBeTrue()
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $run))->toBeTrue()
        ->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();
});

it('a recording that ends on done or skipped is not a failed request', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'result' => "Nothing to film.\n\nVisual capture: skipped — docs only"]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect(WalkthroughTurn::hasFailedChecks($run->refresh()))->toBeFalse()
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $run))->toBeFalse();
});

/** A recording turn a person started, as the buttons and the request tool send it. */
function personRecording(Thread $thread, string $intent = 'record_walkthrough'): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $thread->headTask()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'completed', 'text' => 'Record a walkthrough', 'intent' => $intent, 'author_user_id' => User::factory()->create()->id]);

    return $run;
}

it('a recording a person started clears its checks and can end on the failed line', function () {
    $run = personRecording($this->thread);
    $run->update(['last_result_event' => ['is_error' => false, 'result' => "Still broken.\n\n**Visual capture: failed — the note is missing**"]]);
    $this->thread->update(['steps' => [['title' => 'Check', 'state' => 'active']]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect(WalkthroughTurn::hasFailedChecks($run->refresh()))->toBeTrue()
        ->and($this->thread->refresh()->steps)->toBeNull();
});

it('does not open the pull request of "Record walkthrough & open PR" when the checks failed', function () {
    $this->task->update(['pr_url' => null, 'branch_name' => 'yak/work']);
    $run = personRecording($this->thread, 'record_walkthrough_and_open_pr');
    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: failed — broken']]);

    app(ThreadArtifacts::class)->openPullRequestIfRequested($this->thread->refresh(), $run->refresh());

    Queue::assertNotPushed(CreatePullRequestJob::class);

    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: done (real flow)']]);

    app(ThreadArtifacts::class)->openPullRequestIfRequested($this->thread->refresh(), $run->refresh());

    Queue::assertPushed(CreatePullRequestJob::class);
});

it('a recording that ends with an open question and no capture gives up like any capture-less recording', function () {
    requestWalkthrough($this->thread);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());
    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $run->update(['turn_state' => TurnState::Completed]);
    $this->thread->update(['open_questions' => ['Should archived options show the note?']]);
    $updater = Mockery::mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setWalkthroughUnavailable')->once();
    app()->instance(PullRequestBodyUpdater::class, $updater);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());
    Thread::query()->whereKey($this->thread->id)->update(['lock_holder' => ThreadLockHolder::None->value]);
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread->refresh());

    expect($this->thread->refresh()->walkthrough_requested_at)->toBeNull()
        ->and(recordingRuns($this->thread))->toHaveCount(1);
});

it('marking the checks failed queues one thread state pass and writes no error line', function () {
    Cache::lock(UniqueLock::getKey(new RecordThreadStatesJob($this->thread->id)))->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);
    $run = personRecording($this->thread);
    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: failed — broken']]);

    app(WalkthroughTurn::class)->markChecksFailed($run->refresh());
    app(WalkthroughTurn::class)->markChecksFailed($run->refresh());

    Bus::assertDispatchedTimes(RecordThreadStatesJob::class, 1);
    expect($run->refresh()->last_result_event['is_error'])->toBeFalse()
        ->and($run->endedInError())->toBeFalse()
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $run))->toBeTrue();
});

it('the pull request gate leaves the run readable as a success for the finisher', function () {
    $this->task->update(['pr_url' => null, 'branch_name' => 'yak/work']);
    $run = personRecording($this->thread, 'record_walkthrough_and_open_pr');
    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: failed — broken']]);

    app(ThreadArtifacts::class)->openPullRequestIfRequested($this->thread->refresh(), $run->refresh());

    expect(TurnResult::toAgentRunResult($run->refresh())->isError)->toBeFalse();
});

it('leaves the checks of a turn that already started alone', function () {
    $run = personRecording($this->thread);
    $next = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    $this->thread->update(['steps' => [['title' => 'Its own check', 'state' => 'active']]]);

    app(WalkthroughTurn::class)->afterTurn($this->thread->refresh(), $run->refresh());

    expect($next->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($this->thread->refresh()->steps)->not->toBeNull();
});

it('clears the checks of a recording that was interrupted', function () {
    $run = personRecording($this->thread);
    $run->update(['turn_state' => TurnState::Running]);
    $this->thread->update(['steps' => [['title' => 'A check', 'state' => 'active']]]);
    $events = [];

    app(TurnFinisher::class)->finish($this->thread->refresh(), $run, TurnState::Interrupted, $events);
    app(TurnFinisher::class)->dispatch($events);

    expect($this->thread->refresh()->steps)->toBeNull();
});
