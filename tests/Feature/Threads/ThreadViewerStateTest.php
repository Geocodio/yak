<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadStatus;
use App\Jobs\RecheckWalkthroughRenderJob;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function openPullRequest(Thread $thread, array $overrides = []): ThreadRepository
{
    return ThreadRepository::factory()->create([
        'thread_id' => $thread->id,
        'pull_request_state' => 'open',
        'pull_request_number' => 417,
        'pull_request_url' => 'https://github.com/acme/widgets/pull/417',
        'pull_request_head_sha' => 'abc123',
        'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'passing',
        ...$overrides,
    ]);
}

function rowOf(User $user, Thread $thread): array
{
    $list = ThreadList::for($user);

    return collect([...$list['starred'], ...$list['needsYou'], ...$list['threads']])->firstWhere('id', $thread->public_id);
}

beforeEach(fn () => Http::preventStrayRequests());

it('asks the owner to review a green pull request, then calls it ready once they marked it reviewed', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $repository = openPullRequest($thread);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Checks passed · your review'])
        ->and(ThreadList::for($owner)['attentionCount'])->toBe(1);

    $repository->update(['pull_request_reviewed_marks' => ['alex' => 'abc123']]);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('ready_to_merge');

    $repository->update(['pull_request_head_sha' => 'def456']);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('review_for_you');
});

it('holds the review while Yak still reviews the head commit', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'pr_url' => 'https://github.com/acme/widgets/pull/417', 'context' => json_encode(['head_sha' => 'abc123'])]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Yak reviewing']);
});

it('holds the review until the walkthrough video has rendered', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/walkthrough']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'script', 'type' => 'file', 'created_at' => now()->subMinutes(5)]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Rendering walkthrough']);

    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'cut', 'type' => 'video_cut']);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Checks passed · your review']);
});

it('sends the pull request to review once the walkthrough render failed every try or never finished', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $failed = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $stale = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($failed);
    openPullRequest($stale, ['pull_request_number' => 418, 'pull_request_url' => 'https://github.com/acme/widgets/pull/418']);
    $failedTask = YakTask::factory()->create(['thread_id' => $failed->id, 'branch_name' => 'yak/failed']);
    $staleTask = YakTask::factory()->create(['thread_id' => $stale->id, 'branch_name' => 'yak/stale']);
    Artifact::factory()->create(['yak_task_id' => $failedTask->id, 'role' => 'script', 'type' => 'file', 'created_at' => now()->subMinutes(5)]);
    VideoMetric::factory()->create(['yak_task_id' => $failedTask->id, 'status' => VideoMetric::STATUS_FAILED, 'created_at' => now()->subMinutes(2)]);

    expect(rowOf($owner, $failed))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Rendering walkthrough']);

    VideoMetric::factory()->create(['yak_task_id' => $failedTask->id, 'status' => VideoMetric::STATUS_FAILED, 'created_at' => now()]);
    Artifact::factory()->create(['yak_task_id' => $staleTask->id, 'role' => 'script', 'type' => 'file', 'created_at' => now()->subHours(2)]);

    expect(rowOf($owner, $failed)['viewerState'])->toBe('review_for_you')
        ->and(rowOf($owner, $stale)['viewerState'])->toBe('review_for_you');
});

it('lists a teammate\'s thread that requests the viewer\'s review on Mine', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $reviewer = User::factory()->create(['github_login' => 'ana']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_requested_reviewers' => ['ana']]);

    expect(rowOf($reviewer, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Review requested'])
        ->and(rowOf($owner, $thread)['viewerState'])->toBe('review_for_you');
});

it('shows another person\'s thread as waiting on them', function () {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);

    $row = collect(ThreadList::for($viewer, ThreadListFilter::Everyone)['threads'])->firstWhere('id', $thread->public_id);

    expect($row)->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'Waiting on Sam Lee']);
});

it('fades a quiet thread after the viewer\'s dust setting', function () {
    $owner = User::factory()->create(['dust_after_days' => 3]);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'last_activity_at' => now()->subDays(5)]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'your_turn', 'isDusty' => true, 'idleDays' => 5]);

    $thread->update(['last_pull_request_event_at' => now()->subDay()]);

    expect(rowOf($owner, $thread))->toMatchArray(['isDusty' => false, 'idleDays' => 1]);
});

it('keeps a merged thread in the Merged group for a day', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'status' => ThreadStatus::Closed, 'closed_at' => now()->subHours(2), 'close_reason' => 'pr_merged']);
    openPullRequest($thread, ['pull_request_state' => 'merged']);
    $old = Thread::factory()->create(['created_by_user_id' => $owner->id, 'status' => ThreadStatus::Closed, 'closed_at' => now()->subDays(2), 'close_reason' => 'pr_merged']);

    $merged = ThreadList::for($owner, withSidebarExtras: true)['merged'];

    expect(array_column($merged, 'id'))->toBe([$thread->public_id])
        ->and($merged[0])->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged'])
        ->and($old->public_id)->not->toBeIn(array_column($merged, 'id'));
});

it('sends the viewer\'s grouping and collapsed groups with the list', function () {
    $owner = User::factory()->create(['thread_list_grouping' => 'date', 'thread_list_collapsed' => ['state:merged']]);

    expect(ThreadList::for($owner))->toMatchArray(['grouping' => 'date', 'collapsedGroups' => ['state:merged']]);
});

it('keeps the badge count and Mine membership for a review request on every tab and search', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $reviewer = User::factory()->create(['github_login' => 'Ana']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'title' => 'Retry webhooks']);
    openPullRequest($thread, ['pull_request_requested_reviewers' => ['ana']]);

    expect(ThreadList::isMine($reviewer, $thread))->toBeTrue()
        ->and(ThreadList::for($reviewer)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Closed)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Mine, 'nothing matches this')['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Everyone)['attentionCount'])->toBe(1);
});

it('builds the merged list and unthreaded pull requests only for the sidebar', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);

    expect(ThreadList::for($owner))->not->toHaveKeys(['merged', 'unthreadedPullRequests'])
        ->and(ThreadList::for($owner, withSidebarExtras: true))->toHaveKeys(['merged', 'unthreadedPullRequests']);
});

it('records the thread states again when a walkthrough is recorded, rendered or fails', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    // Each pass holds a short unique lock per thread, so every step starts from a released lock and a fresh fake.
    $fresh = function () use ($thread): void {
        Cache::lock(UniqueLock::getKey(new RecordThreadStatesJob($thread->id)))->forceRelease();
        Bus::fake([RecordThreadStatesJob::class]);
    };

    $fresh();
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'screenshot']);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED]);
    Bus::assertNotDispatched(RecordThreadStatesJob::class);

    $fresh();
    Bus::fake([RecordThreadStatesJob::class, RecheckWalkthroughRenderJob::class]);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'script', 'type' => 'file']);
    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
    // A render that dies silently saves nothing, so the thread is checked again once the wait for its video ran out.
    Bus::assertDispatched(RecheckWalkthroughRenderJob::class, fn (RecheckWalkthroughRenderJob $job): bool => $job->threadId === $thread->id && $job->delay !== null);

    $fresh();
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'cut', 'type' => 'video_cut']);
    Bus::assertDispatched(RecordThreadStatesJob::class);

    $fresh();
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_FAILED]);
    Bus::assertDispatched(RecordThreadStatesJob::class);
});

it('queues a state pass when the wait for a walkthrough video has run out', function () {
    $thread = Thread::factory()->create();
    Cache::lock(UniqueLock::getKey(new RecordThreadStatesJob($thread->id)))->forceRelease();

    (new RecheckWalkthroughRenderJob($thread->id))->handle();

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
});
