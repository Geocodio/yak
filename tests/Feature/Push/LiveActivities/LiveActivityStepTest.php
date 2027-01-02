<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\LiveActivityState;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Events\ThreadActivity;
use App\Jobs\Concerns\AsksClarifyingQuestions;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Jobs\Push\BroadcastLiveActivityJob;
use App\Jobs\Push\SendPendingStepUpdateJob;
use App\Models\Device;
use App\Models\DeviceLiveActivity;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00', 'UTC'));
    $this->thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'public_id' => 'd0e515ef', 'live_activity_channel' => 'dGVzdC1jaGFubmVs']);
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'started_at' => now()]);
});

function useToolIn(Thread $thread, string $tool, string $command = 'ls'): void
{
    event(new ThreadActivity($thread, 1, 1, ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => $tool, 'input' => ['command' => $command]]]]]));
}

/**
 * @return list<array<string, mixed>>
 */
function stepBroadcasts(): array
{
    return array_map(fn ($request) => json_decode($request->body(), true)['aps'], apnsRequests('/4/broadcasts/'));
}

function phoneShowing(Thread $thread): void
{
    DeviceLiveActivity::factory()->create(['thread_id' => $thread->id, 'device_id' => Device::factory()->phone()->forUser(User::factory()->create())->create()->id]);
}

function askInThread(YakTask $task): void
{
    $task->recordClarificationRound([ClarificationQuestion::fromArray([
        'id' => 'on_failure',
        'header' => 'On failure',
        'question' => 'When all retries fail, what should happen to the row?',
        'options' => [
            ['label' => 'Mark the row as failed', 'description' => 'Keep the batch going.'],
            ['label' => 'Fail the whole batch', 'description' => 'Stop at the first failure.'],
        ],
        'multi_select' => false,
    ])], 'I need one decision.');

    $job = new class($task)
    {
        use AsksClarifyingQuestions, GuardsTerminalTaskStatus;

        public function __construct(public YakTask $task) {}

        public function park(): void
        {
            $this->parkedForQuestions = true;
            $this->finishParkingForQuestions();
        }
    };
    $job->park();
}

it('sends a step update with a fixed label', function () {
    fakeApns();

    useToolIn($this->thread, 'Bash', 'rm -rf /tmp/secret-path');

    $requests = apnsRequests('/4/broadcasts/');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->header('apns-priority'))->toBe(['5'])
        ->and($requests[0]->body())->not->toContain('secret-path')
        ->and(stepBroadcasts()[0])->toMatchArray(['timestamp' => 1794830400, 'stale-date' => 1794832200])
        ->and(stepBroadcasts()[0]['content-state']['step'])->toBe('Running a command');
    ContractFixture::assertMatches('app', 'push/live-activity-update', json_decode($requests[0]->body(), true));
});

it('holds back steps for 15 seconds and then sends the latest one', function () {
    fakeApns();
    Queue::fake()->except(BroadcastLiveActivityJob::class);
    useToolIn($this->thread, 'Bash');
    $this->travel(3)->seconds();
    useToolIn($this->thread, 'Read');
    $this->travel(3)->seconds();
    useToolIn($this->thread, 'Edit');

    Cache::forget(LiveActivities::pendingKey($this->thread));
    useToolIn($this->thread, 'Edit');

    expect(stepBroadcasts())->toHaveCount(1);
    Queue::assertPushed(SendPendingStepUpdateJob::class, 1);
    Queue::assertPushed(SendPendingStepUpdateJob::class, fn ($job) => $job->delay->getTimestamp() === 1794830415);

    $this->travel(9)->seconds();
    app()->call([new SendPendingStepUpdateJob($this->thread->id), 'handle']);

    expect(stepBroadcasts())->toHaveCount(2)
        ->and(stepBroadcasts()[1]['content-state']['step'])->toBe('Editing files')
        ->and(stepBroadcasts()[1]['timestamp'])->toBe(1794830415);
});

it('lets a waiting update replace a held-back step and the next tool label through', function () {
    fakeApns();
    Queue::fake()->except(BroadcastLiveActivityJob::class);
    useToolIn($this->thread, 'Bash');
    $this->travel(3)->seconds();
    useToolIn($this->thread, 'Read');

    $this->thread->update(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]);
    $this->travel(12)->seconds();
    app()->call([new SendPendingStepUpdateJob($this->thread->id), 'handle']);

    expect(stepBroadcasts())->toHaveCount(2)->and(stepBroadcasts()[1]['content-state']['step'])->toBe('Waiting for a sandbox');

    $this->travel(16)->seconds();
    useToolIn($this->thread, 'Read');

    expect(stepBroadcasts()[2]['content-state']['step'])->toBe('Reading files');
});

it('reports a cache failure and skips the step update', function () {
    fakeApns();
    Queue::fake();
    Exceptions::fake();
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));

    useToolIn($this->thread, 'Bash');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'cache down');
    Queue::assertNothingPushed();
});

it('costs nothing for a thread without a channel', function () {
    fakeApns();
    Queue::fake();
    $thread = Thread::factory()->create();
    Cache::spy();

    useToolIn($thread, 'Bash');

    Cache::shouldNotHaveReceived('add');
    Cache::shouldNotHaveReceived('put');
    Queue::assertNothingPushed();
});

it('shows waiting, and ends for a block that needs a person', function (ThreadBlockReason $reason) {
    fakeApns();
    phoneShowing($this->thread);

    $this->thread->update(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    expect(apnsRequests('/4/broadcasts/'))->toHaveCount(1)
        ->and(apnsRequests('/4/broadcasts/')[0]->header('apns-priority'))->toBe(['10'])
        ->and(stepBroadcasts()[0]['event'])->toBe('update')
        ->and(stepBroadcasts()[0]['content-state'])->toMatchArray(['state' => 'working', 'step' => 'Waiting for a sandbox'])
        ->and(DeviceLiveActivity::query()->count())->toBe(1);

    $this->thread->update(['blocked_reason' => $reason]);

    expect(stepBroadcasts())->toHaveCount(2)
        ->and(stepBroadcasts()[1]['event'])->toBe('end')
        ->and(stepBroadcasts()[1]['content-state']['state'])->toBe('needs_you')
        ->and(DeviceLiveActivity::query()->count())->toBe(0);
})->with([ThreadBlockReason::UsageLimit, ThreadBlockReason::ServerUnreachable]);

it('deletes the activity rows of an end without a channel', function () {
    fakeApns();
    $thread = Thread::factory()->create();
    phoneShowing($thread);

    app(LiveActivities::class)->end($thread, LiveActivityState::NeedsYou);

    expect(DeviceLiveActivity::query()->count())->toBe(0)->and(apnsRequests('/4/broadcasts/'))->toBeEmpty();
});

it('pushes the question and ends with needs you when one opens', function () {
    fakeApns();
    $this->mock(ThreadPush::class)->shouldReceive('send')->once()->withArgs(fn (PushEvent $event): bool => $event === PushEvent::NeedsYou);
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Running]);

    askInThread($task);

    expect(apnsRequests('/4/broadcasts/'))->toHaveCount(1)->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    ContractFixture::assertMatches('app', 'push/live-activity-end', json_decode(apnsRequests('/4/broadcasts/')[0]->body(), true));
});

it('keeps parking when the live update fails', function () {
    Exceptions::fake();
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Running]);
    $this->mock(LiveActivities::class)->shouldReceive('questionOpened')->andThrow(new RuntimeException('boom'));

    askInThread($task);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'boom');
});

it('hides the step of a private thread only once it read a sensitive connection', function () {
    fakeApns();
    // The model the driver holds is older than the change of visibility.
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['visibility' => 'private']);

    useToolIn($this->thread, 'Bash');
    expect(stepBroadcasts()[0]['content-state'])->toMatchArray(['step' => 'Running a command', 'isPrivate' => false]);

    readsSensitiveConnection($this->thread);
    $this->travel(16)->seconds();
    useToolIn($this->thread, 'Read');

    expect(stepBroadcasts()[1]['content-state'])->toMatchArray(['step' => '', 'isPrivate' => true]);
});

it('queues nothing for a step or a block without a key', function () {
    fakeApns();
    config(['yak.apns.key_path' => null]);
    Queue::fake();

    useToolIn($this->thread, 'Bash');
    $this->thread->update(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    Queue::assertNothingPushed();
});

it('reports a refusal from Apple with its status and reason only', function () {
    Exceptions::fake();
    fakeApns(['api.push.apple.com/*' => Http::response(['reason' => 'BadChannelId'], 400)]);

    useToolIn($this->thread, 'Bash');

    Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), 'status 400') && str_contains($exception->getMessage(), 'BadChannelId') && ! str_contains($exception->getMessage(), 'dGVzdC1jaGFubmVs'));
});

it('sends nothing when the label or the channel is gone before the job runs', function () {
    fakeApns();
    app()->call([new SendPendingStepUpdateJob($this->thread->id), 'handle']);

    Queue::fake();
    useToolIn($this->thread, 'Bash');
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['live_activity_channel' => null]);
    app()->call([Queue::pushed(BroadcastLiveActivityJob::class)->sole(), 'handle']);

    expect(apnsRequests('/4/broadcasts/'))->toBeEmpty();
});

it('ends when the people who can see the thread change', function (string $moment) {
    fakeApns();
    $repository = Repository::factory()->create(['slug' => 'example/api']);
    $this->thread->update(['repo' => 'example/api']);
    [$leaving, $headers] = phoneWithHeaders(['user_id' => User::factory()->create()->id]);
    $staying = Device::factory()->phone()->forUser(User::factory()->create())->create();
    letOpen($repository, RepositoryPermission::Write, $leaving->user, $staying->user);
    askGitHubWhoOpensRepositories();
    foreach ([$leaving, $staying] as $device) {
        DeviceLiveActivity::factory()->create(['thread_id' => $this->thread->id, 'device_id' => $device->id]);
    }

    useToolIn($this->thread, 'Bash');
    expect(stepBroadcasts())->toHaveCount(1)->and(stepBroadcasts()[0]['event'])->toBe('update');

    $repository->people()->where('github_id', $leaving->user->fresh()->github_id)->delete();
    askGitHubWhoOpensRepositories();
    $this->putJson('/api/app/v1/live-activities', ['threads' => [$this->thread->public_id]], $headers)->assertNoContent();
    $this->travel(16)->seconds();
    $moment === 'step' ? useToolIn($this->thread, 'Read') : app(LiveActivities::class)->end($this->thread, LiveActivityState::Finished);

    expect(stepBroadcasts())->toHaveCount(2)
        ->and(stepBroadcasts()[1]['event'])->toBe('end')
        ->and(stepBroadcasts()[1]['content-state'])->toMatchArray(['state' => $moment === 'step' ? 'stopped' : 'finished', 'step' => '', 'isPrivate' => true])
        ->and(DeviceLiveActivity::query()->count())->toBe(0)
        ->and($this->thread->fresh()->live_activity_channel)->toBeNull();
})->with(['step', 'end']);

it('ends with the visibility that the thread has now, whatever the model at hand says', function (string $method) {
    fakeApns();
    phoneShowing($this->thread);
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['visibility' => 'private']);

    app(LiveActivities::class)->{$method}($this->thread, ...($method === 'end' ? [LiveActivityState::Finished] : []));

    expect(stepBroadcasts())->toHaveCount(1)
        ->and(stepBroadcasts()[0]['content-state']['isPrivate'])->toBeTrue()
        ->and($this->thread->fresh()->live_activity_channel)->toBeNull();
})->with(['end', 'threadClosed']);
