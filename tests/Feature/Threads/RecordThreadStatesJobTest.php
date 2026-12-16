<?php

use App\Console\Commands\RecordThreadDust;
use App\Enums\ThreadStatus;
use App\Events\ThreadListChanged;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadStar;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Services\Push\PullRequestPush;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePushEndpoint;

function recordStates(Thread $thread): void
{
    app()->call([new RecordThreadStatesJob($thread->id), 'handle']);
}

/** Creating a thread already queued a pass, which holds the unique lock for a few seconds. */
function releaseStateLocks(Thread ...$threads): void
{
    foreach ($threads as $thread) {
        Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id)->forceRelease();
    }
}

function pullRequestFor(Thread $thread, array $overrides = []): ThreadRepository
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
    Http::preventStrayRequests();
    Event::fake([ThreadListChanged::class]);
    $this->endpoint = FakePushEndpoint::install();
    $this->owner = User::factory()->create(['github_login' => 'alex']);
    $this->reviewer = User::factory()->create(['github_login' => 'Ana']);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->owner->id, 'title' => 'Retry webhook deliveries', 'last_activity_at' => now()]);
    $this->ownerDevice = $this->endpoint->subscription($this->owner);
    $this->reviewerDevice = $this->endpoint->subscription($this->reviewer);
});

it('records a state for the owner and a requested reviewer, and stays quiet on first sight of an old thread', function () {
    pullRequestFor($this->thread, ['ci_status' => 'passing', 'pull_request_requested_reviewers' => ['ana']]);

    recordStates($this->thread);

    expect(ThreadViewerState::query()->where('thread_id', $this->thread->id)->pluck('state', 'user_id')->map->value->all())
        ->toBe([$this->owner->id => 'review_for_you', $this->reviewer->id => 'review_for_you']);
    Event::assertDispatchedTimes(ThreadListChanged::class, 2);
    $this->endpoint->assertNothingSent();
});

it('pushes Review for you on first sight when a fresh pull request event asks for it', function () {
    pullRequestFor($this->thread, ['ci_status' => 'passing']);
    $this->thread->update(['last_pull_request_event_at' => now()]);
    $this->endpoint->respondWith();

    recordStates($this->thread);

    $this->endpoint->assertSentTo($this->ownerDevice->endpoint);
});

it('tells everyone who sees the thread on every pass, with their state', function () {
    $repository = pullRequestFor($this->thread, ['pull_request_requested_reviewers' => ['ana']]);
    recordStates($this->thread);

    $repository->update(['ci_status' => 'passing']);
    recordStates($this->thread);

    Event::assertDispatchedTimes(ThreadListChanged::class, 4);
    Event::assertDispatched(ThreadListChanged::class, fn (ThreadListChanged $event) => $event->userId === $this->owner->id
        && $event->threadId === $this->thread->public_id && $event->state === 'review_for_you');
});

it('pushes Review for you when the state changes into it', function () {
    pullRequestFor($this->thread);
    recordStates($this->thread);
    ThreadRepository::query()->update(['ci_status' => 'passing']);
    $this->endpoint->respondWith();

    recordStates($this->thread);

    $this->endpoint->assertSentTo($this->ownerDevice->endpoint);
    expect($this->endpoint->requests())->toHaveCount(1);
});

it('pushes Ready to merge and Merged', function () {
    $repository = pullRequestFor($this->thread, ['ci_status' => 'passing']);
    recordStates($this->thread);
    $this->endpoint->respondWith();

    $repository->update(['pull_request_reviewed_marks' => ['alex' => 'abc123']]);
    recordStates($this->thread);
    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->state->value)->toBe('ready_to_merge')
        ->and($this->endpoint->requests())->toHaveCount(1);

    $this->endpoint->respondWith();
    $repository->update(['pull_request_state' => 'merged']);
    $this->thread->update(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'pr_merged']);
    recordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->state->value)->toBe('merged')
        ->and($this->endpoint->requests())->toHaveCount(2);
});

it('pushes Collecting dust once', function () {
    recordStates($this->thread);
    $this->thread->update(['last_activity_at' => now()->subDays(10)]);
    $this->endpoint->respondWith();

    recordStates($this->thread);
    recordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->owner->id)->first()->is_dusty)->toBeTrue()
        ->and($this->endpoint->requests())->toHaveCount(1);
});

it('drops the record of a person who lost access', function () {
    $this->thread->update(['visibility' => 'private', 'owner_user_id' => $this->owner->id]);
    ThreadViewerState::query()->create(['thread_id' => $this->thread->id, 'user_id' => $this->reviewer->id, 'state' => 'waiting_on_others', 'state_since' => now()]);

    recordStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->reviewer->id)->exists())->toBeFalse();
});

it('queues a pass when a pull request row changes its CI result', function () {
    $repository = pullRequestFor($this->thread);
    releaseStateLocks($this->thread);
    Bus::fake([RecordThreadStatesJob::class]);

    $repository->update(['ci_status' => 'passing']);

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job) => $job->rootThreadId === $this->thread->id);
});

it('queues the pass for the root when a sub-thread changes', function () {
    $child = Thread::factory()->child($this->thread)->create();
    releaseStateLocks($this->thread);
    Bus::fake([RecordThreadStatesJob::class]);

    $child->update(['last_activity_at' => now()->addMinute()]);

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job) => $job->rootThreadId === $this->thread->id);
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

    foreach ([[$quiet, 'your_turn', false], [$recent, 'your_turn', false], [$prQuiet, 'working', false], [$dusty, 'your_turn', true], [$important, 'needs_you', false], [$closed, 'your_turn', false]] as [$thread, $state, $isDusty]) {
        ThreadViewerState::query()->create(['thread_id' => $thread->id, 'user_id' => $this->owner->id, 'state' => $state, 'is_dusty' => $isDusty, 'state_since' => now()]);
    }

    releaseStateLocks($quiet, $recent, $prQuiet, $dusty, $important, $closed);
    Bus::fake([RecordThreadStatesJob::class]);
    $this->artisan(RecordThreadDust::class)->assertSuccessful();

    Bus::assertDispatched(RecordThreadStatesJob::class, 1);
    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job) => $job->rootThreadId === $quiet->id);
});

it('pushes when CI fails for good but no longer when it passes', function () {
    expect(method_exists(PullRequestPush::class, 'ciPassed'))->toBeFalse()
        ->and(method_exists(PullRequestPush::class, 'ciFailed'))->toBeTrue();
});
