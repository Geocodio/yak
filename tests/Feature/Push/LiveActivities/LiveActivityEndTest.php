<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\PushTokenKind;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadActivity;
use App\Events\TurnFailed;
use App\Events\TurnStarted;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\Push\BroadcastLiveActivityJob;
use App\Jobs\Push\DeleteLiveActivityChannelJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\Device;
use App\Models\DeviceLiveActivity;
use App\Models\DevicePushToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/**
 * A finisher that does no sandbox work.
 */
class NoWorkFinishJob extends FinishThreadTurnJob
{
    protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void {}

    protected function reportFailure(string $message, ?Throwable $cause = null): void {}
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00', 'UTC'));
    $this->driver = User::factory()->create(['name' => 'Test person']);
    $this->thread = Thread::factory()->create([
        'title' => 'Retry failed uploads',
        'public_id' => 'd0e515ef',
        'owner_user_id' => $this->driver->id,
        'live_activity_channel' => 'dGVzdC1jaGFubmVs',
    ]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Running]);
    $this->run = TaskRun::factory()->create([
        'yak_task_id' => $this->task->id,
        'thread_id' => $this->thread->id,
        'driver_user_id' => $this->driver->id,
        'turn_state' => TurnState::Completed,
        'started_at' => now(),
    ]);
});

/**
 * @return list<array<string, mixed>>
 */
function endBroadcasts(): array
{
    return array_map(fn ($request) => json_decode($request->body(), true)['aps'], apnsRequests('/4/broadcasts/'));
}

function activityOnSomePhone(Thread $thread): void
{
    DeviceLiveActivity::factory()->create(['thread_id' => $thread->id, 'device_id' => Device::factory()->phone()->forUser(User::factory()->create())->create()->id]);
}

function finishWithoutWork(TaskRun $run): void
{
    (new NoWorkFinishJob($run->id))->handle(app(ThreadSandbox::class), app(SandboxManager::class));
}

it('ends finished after the finisher, and needs you when a question is open', function () {
    fakeApns();
    fakeAfterTurnCollaborators();
    activityOnSomePhone($this->thread);
    activityOnSomePhone($this->thread);

    finishWithoutWork($this->run);

    expect(endBroadcasts())->toHaveCount(1)
        ->and(endBroadcasts()[0]['event'])->toBe('end')
        ->and(endBroadcasts()[0]['content-state']['state'])->toBe('finished')
        ->and(DeviceLiveActivity::query()->count())->toBe(0);

    $this->task->update(['status' => TaskStatus::AwaitingClarification]);
    finishWithoutWork($this->run);

    expect(endBroadcasts()[1]['content-state']['state'])->toBe('needs_you');
});

it('ends a turn that did not complete', function (TurnState $state, string $expected) {
    fakeApns();
    $this->run->update(['turn_state' => $state]);

    event(new TurnFailed($this->run));

    expect(endBroadcasts())->toHaveCount(1)
        ->and(endBroadcasts()[0]['event'])->toBe('end')
        ->and(endBroadcasts()[0]['content-state']['state'])->toBe($expected);
})->with([
    'failed' => [TurnState::Failed, 'failed'],
    'guard' => [TurnState::StoppedByGuard, 'stopped'],
    'interrupted' => [TurnState::Interrupted, 'stopped'],
]);

it('sends no second end for a failed turn', function () {
    fakeApns();
    fakeAfterTurnCollaborators();
    $this->run->update(['turn_state' => TurnState::Failed]);

    event(new TurnFailed($this->run));
    finishWithoutWork($this->run);
    (new NoWorkFinishJob($this->run->id))->failed(new RuntimeException('late'));
    $reviewRun = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->task->id, 'kind' => TaskRunKind::Review, 'turn_state' => TurnState::Failed]);
    app(DispatchAfterTurnWork::class)->handle(new TurnFailed($reviewRun));

    expect(endBroadcasts())->toHaveCount(1);
});

it('ends when the finisher times out', function () {
    fakeApns();
    activityOnSomePhone($this->thread);

    (new NoWorkFinishJob($this->run->id))->failed(new RuntimeException('timeout'));

    expect(endBroadcasts())->toHaveCount(1)
        ->and(endBroadcasts()[0]['content-state']['state'])->toBe('finished')
        ->and(DeviceLiveActivity::query()->count())->toBe(0);
});

it('reports a failing end and still runs reportFailure', function () {
    Exceptions::fake();
    $this->mock(LiveActivities::class)->shouldReceive('turnSettled')->andThrow(new RuntimeException('boom'));
    $reported = false;
    $job = new class($this->run->id, $reported) extends NoWorkFinishJob
    {
        public function __construct(int $taskRunId, public bool &$reported)
        {
            parent::__construct($taskRunId);
        }

        protected function reportFailure(string $message, ?Throwable $cause = null): void
        {
            $this->reported = true;
        }
    };

    $job->failed(new RuntimeException('late'));

    expect($reported)->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'boom');
});

it('sends one end when a question is parked and the turn then settles', function () {
    fakeApns();
    $this->task->update(['status' => TaskStatus::AwaitingClarification]);

    app(LiveActivities::class)->questionOpened($this->thread);
    app(LiveActivities::class)->turnSettled($this->run);

    expect(endBroadcasts())->toHaveCount(1);
});

it('reads the settled turn again and leaves the given run untouched', function () {
    fakeApns();
    $stale = TaskRun::query()->findOrFail($this->run->id);
    TaskRun::query()->whereKey($this->run->id)->update(['turn_state' => TurnState::Failed]);

    app(LiveActivities::class)->turnSettled($stale);

    expect($stale->turn_state)->toBe(TurnState::Completed)->and(endBroadcasts())->toBeEmpty();
});

it('ends the activity and then deletes the channel when the thread closes', function () {
    fakeApns();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    activityOnSomePhone($this->thread);

    app(ThreadCloser::class)->close($this->thread->fresh(), 'merged');

    $requests = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($request) => str_contains($request->url(), 'push.apple.com'));
    expect($requests->map(fn ($request) => $request->method())->values()->all())->toBe(['POST', 'DELETE'])
        ->and(endBroadcasts()[0]['event'])->toBe('end')
        ->and($this->thread->fresh()->live_activity_channel)->toBeNull()
        ->and(DeviceLiveActivity::query()->count())->toBe(0);
});

it('chains the channel delete behind the end so a retried end still has its channel', function () {
    fakeApns();
    Queue::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    app(ThreadCloser::class)->close($this->thread->fresh(), 'merged');

    Queue::assertPushed(BroadcastLiveActivityJob::class, fn ($job) => $job->event === 'end' && count($job->chained) === 1 && unserialize($job->chained[0]) instanceof DeleteLiveActivityChannelJob);
    Queue::assertNotPushed(DeleteLiveActivityChannelJob::class);
});

it('ends and deletes the channel of a deleted thread after its row is gone', function () {
    fakeApns();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $this->run->update(['turn_state' => TurnState::Running]);
    Queue::fake();

    app(ThreadDeleter::class)->delete($this->thread->fresh());

    expect(Thread::query()->withoutGlobalScopes()->whereKey($this->thread->id)->exists())->toBeFalse();
    $end = Queue::pushed(BroadcastLiveActivityJob::class, fn ($job) => count($job->chained) === 1)->sole();
    app()->call([$end, 'handle']);
    app()->call([unserialize($end->chained[0]), 'handle']);

    expect(endBroadcasts())->toHaveCount(1)
        ->and(endBroadcasts()[0]['event'])->toBe('end')
        ->and(apnsRequests('/1/apps/'))->toHaveCount(1);
});

it('reports a channel delete that is still unavailable on the last attempt and keeps the column', function () {
    Exceptions::fake();
    fakeApns(['api-manage-broadcast.push.apple.com:2196/*' => Http::response(['reason' => 'ServiceUnavailable'], 503)]);
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(3);
    $queueJob->shouldNotReceive('release');
    $job = new DeleteLiveActivityChannelJob($this->thread->id, 'dGVzdC1jaGFubmVs');
    $job->setJob($queueJob);

    app()->call([$job, 'handle']);

    Exceptions::assertReportedCount(1);
    expect($this->thread->fresh()->live_activity_channel)->toBe('dGVzdC1jaGFubmVs');
});

it('keeps a thread that read a sensitive connection off the lock screen for every viewer', function () {
    fakeApns();
    $recipient = User::factory()->create(['name' => 'Test recipient']);
    $this->thread->update(['visibility' => 'private', 'live_activity_channel' => null]);
    readsSensitiveConnection($this->thread);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $recipient->id]);
    DevicePushToken::factory()->create(['device_id' => Device::factory()->phone()->forUser($this->driver)->create()->id, 'kind' => PushTokenKind::LiveActivityStart, 'token' => str_repeat('b2', 32)]);
    alertTokenFor($this->driver, str_repeat('e5', 32));
    alertTokenFor($recipient, str_repeat('f6', 32));
    $this->run->update(['turn_state' => TurnState::Running]);
    $useTool = fn (string $tool, string $command) => event(new ThreadActivity($this->thread->fresh(), 1, 1, ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => $tool, 'input' => ['command' => $command]]]]]));

    $useTool('Bash', 'rm -rf /tmp/secret-path');
    event(new TurnStarted($this->run));
    $this->travel(16)->seconds();
    $useTool('Read', 'cat Retry failed uploads');
    app(ThreadPush::class)->send(PushEvent::NeedsYou, $this->thread->fresh(), [$this->driver, $recipient], 'Retry failed uploads needs a decision');
    $this->run->update(['turn_state' => TurnState::Failed]);
    event(new TurnFailed($this->run));

    $alerts = array_filter(apnsRequests('/3/device/'), fn ($request) => $request->header('apns-push-type') === ['alert']);
    // The needs-you alert reaches the owner and the recipient; the failed turn alerts the owner once more.
    expect(array_count_values(array_map(fn ($alert) => basename($alert->url()), $alerts)))->toBe([str_repeat('e5', 32) => 2, str_repeat('f6', 32) => 1]);
    foreach ($alerts as $alert) {
        expect(json_decode($alert->body(), true)['aps']['alert'])->toBe(['title' => 'Private thread', 'body' => 'Open Yak to read it.']);
    }

    $activity = [...array_filter(apnsRequests('/3/device/'), fn ($request) => $request->header('apns-push-type') === ['liveactivity']), ...apnsRequests('/4/broadcasts/')];
    expect(count($activity))->toBeGreaterThanOrEqual(3);
    foreach ($activity as $request) {
        expect(json_decode($request->body(), true)['aps']['content-state'])->toMatchArray(['step' => '', 'isPrivate' => true]);
    }

    foreach (Http::recorded() as [$request]) {
        expect($request->body())->not->toContain('Retry failed uploads')
            ->and($request->body())->not->toContain('secret-path');
    }
});
