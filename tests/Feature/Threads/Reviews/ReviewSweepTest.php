<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Http\Resources\ReviewStatusData;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\ReviewAddressItem;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 42);
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->finding = addressFinding($this->review, 'must_fix');
});

/**
 * @param  array<string, mixed>  $row
 * @param  array<string, mixed>  $thread
 */
function loopCaseBacklog(int $number, int $ownerId, array $row = [], array $thread = []): void
{
    $owner = Thread::factory()->create(['created_by_user_id' => $ownerId, 'repo' => 'acme/app', ...$thread]);
    YakTask::factory()->create(['thread_id' => $owner->id, 'repo' => 'acme/app', 'pr_url' => "https://github.com/acme/app/pull/{$number}"]);
    addressPullRequest($owner, $number)->update(['pull_request_head_moved_at' => null, ...$row]);
    addressFinding(addressReview($number), 'must_fix');
}

function loopCaseSweep(): void
{
    Cache::flush();
    test()->artisan('yak:review-loops:sweep')->assertSuccessful();
}

/** @return list<int> the pull requests the sweep has queued, in order */
function loopCaseQueued(): array
{
    return Queue::pushed(AdvanceReviewLoopJob::class)->map(fn (AdvanceReviewLoopJob $job): int => (int) basename($job->pullRequestUrl))->values()->all();
}

it('releases the backlog one pull request at a time, newest first, and goes on behind one that does not start', function (): void {
    loopCaseRow()->update(['review_stopped_for' => 'person']);
    loopCaseBacklog(301, $this->jane->id);
    loopCaseBacklog(302, $this->jane->id);
    loopCaseBacklog(303, $this->jane->id, thread: ['status' => ThreadStatus::Closed]);
    loopCaseBacklog(304, $this->jane->id, ['pull_request_closed_at' => now()->addMinute()]);
    loopCaseBacklog(305, $this->jane->id, ['pull_request_opened_by_yak' => false]);
    $sweep = fn () => test()->artisan('yak:review-loops:sweep')->assertSuccessful();

    $sweep();
    $sweep();
    expect(loopCaseQueued())->toBe([302]);

    $this->travel(6)->minutes();
    Cache::lock('laravel_unique_job:' . AdvanceReviewLoopJob::class . ':https://github.com/acme/app/pull/302')->forceRelease();
    $sweep();
    expect(loopCaseQueued())->toBe([302, 301]);

    // Each one is tried again only hours later.
    $this->travel(5)->hours();
    $sweep();
    expect(loopCaseQueued())->toBe([302, 301]);

    $this->travel(2)->hours();
    Cache::lock('laravel_unique_job:' . AdvanceReviewLoopJob::class . ':https://github.com/acme/app/pull/302')->forceRelease();
    $sweep();
    expect(loopCaseQueued())->toBe([302, 301, 302]);
});

it('holds the backlog while the loop works on another pull request, and leaves alone what a person or a limit holds', function (): void {
    loopCaseBacklog(301, $this->jane->id);
    $running = loopCaseReviewTask(TaskStatus::Running);
    loopCaseRow()->update(['review_rounds' => 1]);

    loopCaseSweep();
    expect(loopCaseQueued())->toBe([]);

    $running->delete();
    $turn = loopCaseTurn($this->thread, 'running');
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([]);

    $turn->update(['turn_state' => 'completed']);
    loopCaseRow()->update(['review_fix_run_id' => $turn->id]);
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([]);
    loopCaseRow()->update(['review_fix_run_id' => null]);

    foreach (['person', 'usage_limit'] as $stop) {
        loopCaseRow()->update(['review_stopped_for' => $stop]);
        loopCaseSweep();
    }

    expect(loopCaseQueued())->toBe([301]);
});

it('advances what waits for a person or the clock: a reset usage limit and a stop that has ended', function (): void {
    loopCaseRow()->update(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()->subHour(), 'review_stopped_for' => 'returned', 'review_rounds' => 8]);
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([]);

    loopCasePlan($this->thread, "finding:{$this->finding->id}", 'skipped', ['task_run_id' => null]);
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([214])
        ->and(ReviewStatusData::for(loopCaseRow())['key'])->not->toBe('needs_you');

    loopCaseRow()->update(['review_stopped_for' => null, 'review_rounds' => null, 'pull_request_head_sha' => LOOP_CASE_SHA]);
    Queue::fake();
    $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);
    ReviewAddressItem::query()->delete();
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([214]);
});

it('leaves alone a pull request that is merged or only read', function (): void {
    foreach ([['pull_request_state' => 'merged'], ['role' => 'context']] as $facts) {
        loopCaseProbe(function () use ($facts): void {
            loopCaseRow()->update($facts);
            loopCaseSweep();
        });
    }

    expect(loopCaseQueued())->toBe([]);
    loopCaseSweep();
    expect(loopCaseQueued())->toBe([214]);
});

it('looks at an idle pull request again only after five minutes or a change to its row', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    $sweep = fn () => test()->artisan('yak:review-loops:sweep')->assertSuccessful();
    $sweep();
    addressFinding($this->review, 'must_fix');
    $sweep();
    expect(loopCaseQueued())->toBe([]);

    $this->travel(1)->seconds();
    loopCaseRow()->touch();
    $sweep();
    expect(loopCaseQueued())->toBe([214]);

    PrReviewFinding::query()->update(['resolution_status' => 'fixed']);
    Cache::lock('laravel_unique_job:' . AdvanceReviewLoopJob::class . ':' . LOOP_CASE_URL)->forceRelease();
    Queue::fake();
    $sweep();
    addressFinding($this->review, 'must_fix');
    $sweep();
    expect(loopCaseQueued())->toBe([]);

    $this->travel(6)->minutes();
    $sweep();
    expect(loopCaseQueued())->toBe([214]);
});

it('finishes a fix turn whose finish job was lost, and not while the turn may still be pushing', function (): void {
    $run = loopCaseTurn($this->thread, 'completed', ['finished_at' => now()]);
    $active = loopCaseTurn($this->thread, 'running', ['finished_at' => null]);
    loopCaseRow()->update(['review_fix_run_id' => $run->id]);
    addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 215)->update(['review_fix_run_id' => $active->id]);

    $this->travel(34)->minutes();
    loopCaseSweep();
    Queue::assertNotPushed(FinishFixTurnJob::class);

    $this->travel(2)->minutes();
    loopCaseSweep();
    Queue::assertPushed(FinishFixTurnJob::class, 1);
    Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $run->id);
});

it('reads teammate feedback from before authors were checked, three pull requests at a time and each once an hour', function (): void {
    loopCaseRow()->update(['review_stopped_for' => 'failed']);

    foreach ([214, 301, 302, 303] as $number) {
        $number === 214 ?: addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), $number);
        PrTeammateReview::factory()->create(['repo' => 'acme/app', 'pr_number' => $number, 'pr_url' => "https://github.com/acme/app/pull/{$number}", 'state' => 'changes_requested', 'author_permitted' => null]);
    }

    $sweep = fn () => test()->artisan('yak:review-loops:sweep')->assertSuccessful();
    $sweep();
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 3);
    $sweep();
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 4);
    $sweep();
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 4);
});
