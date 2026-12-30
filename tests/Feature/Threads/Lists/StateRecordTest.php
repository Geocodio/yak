<?php

use App\Console\Commands\RecordThreadDust;
use App\Enums\QueuePauseReason;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadState;
use App\Enums\ThreadStatus;
use App\Events\ThreadListChanged;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Device;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadStar;
use App\Models\ThreadView;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\PullRequestPush;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadQueue;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakePushEndpoint;

function listsRecordStates(Thread $thread): void
{
    app()->call([new RecordThreadStatesJob($thread->id), 'handle']);
}

/** Creating a thread already queued a pass, which holds the unique lock for a few seconds. */
function listsReleaseStateLocks(Thread ...$threads): void
{
    foreach ($threads as $thread) {
        Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id)->forceRelease();
    }
}

function listsPullRequestRow(Thread $thread, array $overrides = []): ThreadRepository
{
    return ThreadRepository::factory()->create([
        'thread_id' => $thread->id,
        'pull_request_state' => 'open',
        'pull_request_number' => 417,
        'pull_request_url' => 'https://github.com/acme/widgets/pull/417',
        'pull_request_head_sha' => 'abc123',
        'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'pending',
        ...$overrides,
    ]);
}

beforeEach(function () {
    Event::fake([ThreadListChanged::class]);
    $this->endpoint = FakePushEndpoint::install();
    $this->owner = User::factory()->create(['github_login' => 'alex']);
    $this->reviewer = User::factory()->create(['github_login' => 'Ana']);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->owner->id, 'title' => 'Retry webhook deliveries', 'last_activity_at' => now()]);
    $this->ownerDevice = $this->endpoint->subscription($this->owner);
    $this->reviewerDevice = $this->endpoint->subscription($this->reviewer);
});

it('records a state for the owner and a requested reviewer, and stays quiet on first sight of an old thread', function () {
    listsPullRequestRow($this->thread, ['ci_status' => 'passing', 'pull_request_requested_reviewers' => ['ana']]);

    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('thread_id', $this->thread->id)->pluck('state', 'user_id')->map->value->all())
        ->toBe([$this->owner->id => 'review_for_you', $this->reviewer->id => 'review_for_you']);
    Event::assertDispatchedTimes(ThreadListChanged::class, 2);
    $this->endpoint->assertNothingSent();
});

it('tells everyone who sees the thread on every pass, with their state', function () {
    $repository = listsPullRequestRow($this->thread, ['pull_request_requested_reviewers' => ['ana']]);
    listsRecordStates($this->thread);

    $repository->update(['ci_status' => 'passing']);
    listsRecordStates($this->thread);

    Event::assertDispatchedTimes(ThreadListChanged::class, 4);
    Event::assertDispatched(ThreadListChanged::class, fn (ThreadListChanged $event) => $event->userId === $this->owner->id
        && $event->threadId === $this->thread->public_id && $event->state === 'review_for_you');
});

it('pushes Review for you after a trip to a computer only when a pull request moved meanwhile', function (bool $hasMoved, bool $isOfSubThread) {
    $worker = $isOfSubThread ? Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'created_by_user_id' => $this->owner->id]) : $this->thread;
    listsPullRequestRow($worker, ['ci_status' => 'passing']);
    listsRecordStates($this->thread);
    $this->travel(1)->minutes();
    $device = Device::factory()->forUser($this->owner)->create();
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $device->id, 'owner_changed_at' => now()])->save();
    listsRecordStates($this->thread);
    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->sole()->state)->toBe(ThreadState::Teleported);

    $this->travel(5)->minutes();
    if ($hasMoved) {
        $worker->update(['last_pull_request_event_at' => now()]);
        $this->endpoint->respondWith();
    }
    $this->travel(5)->minutes();
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Yak, 'owner_device_id' => null, 'owner_changed_at' => now()])->save();
    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->sole()->state)->toBe(ThreadState::ReviewForYou);
    $hasMoved ? $this->endpoint->assertSentTo($this->ownerDevice->endpoint) : $this->endpoint->assertNothingSent();
})->with([
    'it did not move' => [false, false],
    'it moved' => [true, false],
    'the one of a sub-thread did not move' => [false, true],
    'the one of a sub-thread moved' => [true, true],
]);

it('pushes Review for you on a change into it, and on first sight only after a fresh pull request event', function () {
    listsPullRequestRow($this->thread);
    listsRecordStates($this->thread);
    ThreadRepository::query()->update(['ci_status' => 'passing']);
    $this->endpoint->respondWith();

    listsRecordStates($this->thread);

    $this->endpoint->assertSentTo($this->ownerDevice->endpoint);
    expect($this->endpoint->requests())->toHaveCount(1);

    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->owner->id]);
    listsPullRequestRow($this->thread, ['ci_status' => 'passing']);
    $this->thread->update(['last_pull_request_event_at' => now()]);
    $this->endpoint->respondWith();

    listsRecordStates($this->thread);

    expect($this->endpoint->requests())->toHaveCount(2);
});

it('pushes Ready to merge and Merged', function () {
    $repository = listsPullRequestRow($this->thread, ['ci_status' => 'passing']);
    listsRecordStates($this->thread);
    $this->endpoint->respondWith();

    $repository->update(['pull_request_reviewed_marks' => ['alex' => 'abc123']]);
    listsRecordStates($this->thread);
    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->state->value)->toBe('ready_to_merge')
        ->and($this->endpoint->requests())->toHaveCount(1);

    $this->endpoint->respondWith();
    $repository->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->thread->update(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'pr_merged']);
    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->state->value)->toBe('merged')
        ->and($this->endpoint->requests())->toHaveCount(2);
});

it('pushes Merged for a thread that stays open, and not again when it comes back to Merged', function (array $change) {
    $repository = listsPullRequestRow($this->thread, ['ci_status' => 'passing']);
    listsRecordStates($this->thread);
    $state = fn (): ThreadState => ThreadViewerState::query()->where('user_id', $this->owner->id)->sole()->state;

    $this->travel(1)->minutes();
    $this->endpoint->respondWith()->respondWith();
    $repository->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    listsRecordStates($this->thread);
    expect($state())->toBe(ThreadState::Merged)
        ->and($this->endpoint->requests())->toHaveCount(1);

    $this->travel(1)->minutes();
    $this->thread->update(['remaining_work' => 'the docs']);
    listsRecordStates($this->thread);
    expect($state())->toBe(ThreadState::YourTurn);

    $this->travel(1)->minutes();
    $this->thread->update($change);
    listsRecordStates($this->thread);
    expect($state())->toBe(ThreadState::Merged)
        ->and($this->endpoint->requests())->toHaveCount(1);
})->with([
    'nothing is left to do' => fn () => ['remaining_work' => null],
    'the thread closes' => fn () => ['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'pr_merged'],
]);

it('pushes Merged for a merge that another state hid at first, unless the person opened the thread since', function (bool $hasOpenedSince) {
    $repository = listsPullRequestRow($this->thread, ['ci_status' => 'passing']);
    listsRecordStates($this->thread);
    $state = fn (): ThreadState => ThreadViewerState::query()->where('user_id', $this->owner->id)->sole()->state;

    $this->travel(1)->minutes();
    $this->endpoint->respondWith();
    ThreadView::markSeen($this->owner, $this->thread);
    $this->travel(1)->minutes();
    $this->thread->update(['remaining_work' => 'the docs']);
    $repository->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->travel(5)->seconds();
    listsRecordStates($this->thread);
    expect($state())->toBe(ThreadState::YourTurn)
        ->and($this->endpoint->requests())->toBeEmpty();

    $this->travel(1)->minutes();
    if ($hasOpenedSince) {
        ThreadView::markSeen($this->owner, $this->thread);
    }
    $this->thread->update(['remaining_work' => null]);
    listsRecordStates($this->thread);
    expect($state())->toBe(ThreadState::Merged)
        ->and($this->endpoint->requests())->toHaveCount($hasOpenedSince ? 0 : 1);
})->with(['not opened since' => false, 'opened since' => true]);

it('stays quiet about a merge of last week that it reads as merged for the first time', function () {
    listsPullRequestRow($this->thread, ['ci_status' => 'passing', 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subWeek()]);
    ThreadViewerState::query()->create(['thread_id' => $this->thread->id, 'user_id' => $this->owner->id, 'state' => ThreadState::YourTurn, 'is_dusty' => false, 'state_since' => now()->subWeeks(2)]);
    $this->endpoint->respondWith();

    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->sole()->state)->toBe(ThreadState::Merged)
        ->and($this->endpoint->requests())->toBeEmpty();
});

it('pushes Collecting dust once', function () {
    listsRecordStates($this->thread);
    $this->thread->update(['last_activity_at' => now()->subDays(10)]);
    $this->endpoint->respondWith()->respondWith();

    listsRecordStates($this->thread);
    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->is_dusty)->toBeTrue()
        ->and($this->endpoint->requests())->toHaveCount(1);
});

it('drops the record of a person who lost access', function () {
    $this->thread->update(['visibility' => 'private', 'owner_user_id' => $this->owner->id]);
    ThreadViewerState::query()->create(['thread_id' => $this->thread->id, 'user_id' => $this->reviewer->id, 'state' => 'waiting_on_others', 'state_since' => now()]);

    listsRecordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->reviewer->id)->exists())->toBeFalse();
});

it('queues a pass for the root on every change that can move a state', function () {
    $thread = $this->thread;
    $repository = listsPullRequestRow($thread);
    $child = Thread::factory()->child($thread)->create(['start_requested_at' => now()]);
    $assertQueuesPass = function (Closure $change) use ($thread): void {
        listsReleaseStateLocks($thread);
        Bus::fake([RecordThreadStatesJob::class]);
        $change();
        Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
    };

    $assertQueuesPass(fn () => $repository->update(['ci_status' => 'passing']));
    $assertQueuesPass(fn () => $child->update(['last_activity_at' => now()->addMinute()]));
    $assertQueuesPass(fn () => app(ChildSpawner::class)->finishStartRequest($child->id));

    $assertQueuesPass(fn () => app(ThreadQueue::class)->pauseForDecisionLocked($thread, $this->owner));
    expect($thread->fresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);
    $assertQueuesPass(fn () => app(ThreadQueue::class)->liftDecisionPauseLocked($thread));
    expect($thread->fresh()->queue_paused_reason)->toBeNull();
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();
    $assertQueuesPass(fn () => app(ThreadQueue::class)->clearWhenNothingWaits($thread));
    expect($thread->fresh()->queue_paused_reason)->toBeNull();

    foreach ([
        ['queued_for_slot_at' => now()],
        ['start_requested_at' => now()],
        ['stack_stopped_at' => now()],
        ['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE],
        ['publish_acknowledged_at' => now()],
    ] as $change) {
        $assertQueuesPass(fn () => $thread->forceFill($change)->save());
    }

    $task = null;
    $assertQueuesPass(function () use (&$task): void {
        $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'thread_id' => null, 'pr_url' => 'https://github.com/acme/widgets/pull/417', 'status' => TaskStatus::Running]);
    });
    $assertQueuesPass(fn () => $task->update(['status' => TaskStatus::Success]));
});

it('tells only the person who starred', function () {
    ThreadStar::query()->create(['user_id' => $this->reviewer->id, 'thread_id' => $this->thread->id]);

    Event::assertDispatched(ThreadListChanged::class, fn (ThreadListChanged $event) => $event->userId === $this->reviewer->id);
    Event::assertDispatchedTimes(ThreadListChanged::class, 1);
});

it('re-checks only quiet open threads with a calm record', function () {
    $old = now()->subDays(5);
    $this->owner->forceFill(['dust_after_days' => 3])->save();
    $quiet = Thread::factory()->create(['last_activity_at' => $old]);
    $recent = Thread::factory()->create(['last_activity_at' => now()]);
    $prQuiet = Thread::factory()->create(['last_activity_at' => $old, 'last_pull_request_event_at' => now()]);
    $dusty = Thread::factory()->create(['last_activity_at' => $old]);
    $important = Thread::factory()->create(['last_activity_at' => $old]);
    $closed = Thread::factory()->closed()->create(['last_activity_at' => $old]);
    $merged = Thread::factory()->create(['last_activity_at' => $old]);

    foreach ([[$quiet, 'your_turn', false], [$merged, 'merged', false], [$recent, 'your_turn', false], [$prQuiet, 'working', false], [$dusty, 'your_turn', true], [$important, 'needs_you', false], [$closed, 'your_turn', false]] as [$thread, $state, $isDusty]) {
        ThreadViewerState::query()->create(['thread_id' => $thread->id, 'user_id' => $this->owner->id, 'state' => $state, 'is_dusty' => $isDusty, 'state_since' => now()]);
    }

    listsReleaseStateLocks($quiet, $merged, $recent, $prQuiet, $dusty, $important, $closed);
    Bus::fake([RecordThreadStatesJob::class]);
    $this->artisan(RecordThreadDust::class)->assertSuccessful();

    expect(Bus::dispatched(RecordThreadStatesJob::class)->pluck('rootThreadId')->all())->toEqualCanonicalizing([$quiet->id, $merged->id]);
});

it('pushes when CI fails for good but not when it passes', function () {
    Http::fake([
        'api.github.com/repos/*/pulls' => Http::response(['number' => 42, 'html_url' => 'https://github.com/org/my-repo/pull/42']),
        'api.github.com/*' => Http::response(['ok' => true]),
    ]);
    Process::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    config()->set('yak.max_attempts', 2);
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo', 'default_branch' => 'main']);
    $push = Mockery::spy(PullRequestPush::class);
    app()->instance(PullRequestPush::class, $push);
    $newTask = fn (int $attempts) => YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/FIX-' . $attempts, 'source' => 'manual', 'attempts' => $attempts, 'thread_id' => $this->thread->id]);

    (new ProcessCIResultJob($newTask(1), true))->handle();
    $push->shouldNotHaveReceived('ciFailed');

    (new ProcessCIResultJob($newTask(3), false, 'Still failing'))->handle();
    $push->shouldHaveReceived('ciFailed')->once();
});

it('keeps the push when the broadcast fails', function () {
    // Back to the real dispatcher with a broadcaster that is down.
    app()->forgetInstance('events');
    Facade::clearResolvedInstance('events');
    Broadcast::extend('down', fn () => throw new RuntimeException('Reverb is down'));
    config()->set('broadcasting.connections.down', ['driver' => 'down']);
    config()->set('broadcasting.default', 'down');
    listsPullRequestRow($this->thread, ['ci_status' => 'passing']);
    $this->thread->update(['last_pull_request_event_at' => now()]);
    $this->endpoint->respondWith();

    listsRecordStates($this->thread);

    $this->endpoint->assertSentTo($this->ownerDevice->endpoint);
});

it('takes the unique lock of a pass only once the open transaction commits', function () {
    $thread = Thread::factory()->create();
    listsReleaseStateLocks($thread);
    Bus::fake([RecordThreadStatesJob::class]);
    $lockKey = 'laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id;

    DB::transaction(function () use ($thread, $lockKey): void {
        RecordThreadStatesJob::dispatchFor($thread->id);

        $lock = Cache::lock($lockKey);
        expect($lock->get())->toBeTrue();
        $lock->release();
        Bus::assertNotDispatched(RecordThreadStatesJob::class);
    });

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
    expect(Cache::lock($lockKey)->get())->toBeFalse();
});
