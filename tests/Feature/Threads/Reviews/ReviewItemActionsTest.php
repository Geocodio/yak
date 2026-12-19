<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadReviewTabData;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\DismissReviewItemJob;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadReviews;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->finding = addressFinding($this->review, 'should_fix');
    $this->key = "finding:{$this->finding->id}";
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_number', 214)->firstOrFail();
});

/** @param array<string, mixed> $body */
function pressItem(object $test, string $action, array $body = [], ?User $as = null)
{
    return test()->actingAs($as ?? $test->jane)->postJson(route('threads.review-items', $test->thread), ['repo' => 'acme/app', 'number' => 214, 'key' => $test->key, 'action' => $action, ...$body]);
}

function pressLoop(object $test, string $action, ?User $as = null)
{
    return test()->actingAs($as ?? $test->jane)->postJson(route('threads.review-loop', $test->thread), ['repo' => 'acme/app', 'number' => 214, 'action' => $action]);
}

it('writes a queued request with the person and wakes the loop, once however often it is pressed', function (): void {
    pressItem($this, 'fix')->assertRedirect();
    pressItem($this, 'fix')->assertRedirect();

    $row = ReviewAddressItem::query()->sole();
    expect($row)->request->toBe('fix')->status->toBe('queued')->requested_by_user_id->toBe($this->jane->id)->task_run_id->toBeNull()->item_key->toBe($this->key);
    Queue::assertPushed(AdvanceReviewLoopJob::class, fn (AdvanceReviewLoopJob $job): bool => $job->pullRequestUrl === 'https://github.com/acme/app/pull/214');
});

it('lets a person undo a queued request and refuses one Yak has started', function (): void {
    pressItem($this, 'fix')->assertRedirect();
    pressItem($this, 'undo')->assertRedirect();

    expect(ReviewAddressItem::query()->count())->toBe(0);

    pressItem($this, 'fix')->assertRedirect();
    ReviewAddressItem::query()->update(['task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id]);

    pressItem($this, 'undo')->assertStatus(422)->assertJsonPath('message', 'Yak has already started on this item.');
    expect(ReviewAddressItem::query()->count())->toBe(1);
});

it('settles a dismissed finding as won\'t fix, leaves it to a job on GitHub, and takes the loop off it', function (): void {
    pressItem($this, 'dismiss')->assertRedirect();

    $row = ReviewAddressItem::query()->sole();
    expect($row->status)->toBe('wont_fix')->and($row->request)->toBeNull();
    Queue::assertPushed(DismissReviewItemJob::class, fn (DismissReviewItemJob $job): bool => $job->itemId === $row->id);
    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('fix');

    pressItem($this, 'dismiss')->assertStatus(422);
});

it('takes a request back to a person who dismisses the item', function (): void {
    pressItem($this, 'fix')->assertRedirect();
    pressItem($this, 'dismiss')->assertRedirect();

    expect(ReviewAddressItem::query()->sole()->status)->toBe('wont_fix');
});

it('reverts only a fix that has a commit and picks an option only where Yak made a choice', function (): void {
    pressItem($this, 'revert')->assertStatus(422)->assertJsonPath('message', 'Only a fix with a commit can be reverted.');
    pressItem($this, 'option', ['option' => 'Chunk it'])->assertStatus(422);

    ReviewAddressItem::query()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $this->key, 'kind' => 'finding', 'source' => 'yak', 'summary' => 'Export loads every row.', 'status' => 'fixed', 'sha' => 'b72d4f1', 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id, 'choice' => ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]]]);

    pressItem($this, 'option', ['option' => 'Cache it'])->assertStatus(422);
    pressItem($this, 'option', ['option' => 'Chunk it'])->assertRedirect();

    expect(ReviewAddressItem::query()->latest('id')->first())->request->toBe('option:Chunk it')->sha->toBe('b72d4f1')->task_run_id->toBeNull();
    pressItem($this, 'revert')->assertStatus(422)->assertJsonPath('message', 'Another request waits for this item. Undo it first.');
});

it('refuses people who cannot drive the thread and items of another pull request', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Private]);
    $stranger = User::factory()->create();

    pressItem($this, 'fix', [], $stranger)->assertNotFound();
    pressLoop($this, 'fix_all', $stranger)->assertNotFound();
    test()->actingAs($this->jane)->postJson(route('threads.review-items', $this->thread), ['repo' => 'acme/app', 'number' => 999, 'key' => $this->key, 'action' => 'fix'])->assertNotFound();
    expect(ReviewAddressItem::query()->count())->toBe(0);
});

it('lifts a stop and starts the loop on fix_all and continue, but refuses continue before a usage limit resets', function (): void {
    pressLoop($this, 'continue')->assertStatus(422)->assertJsonPath('message', 'Yak is not stopped.');

    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 3]);
    pressLoop($this, 'continue')->assertRedirect();

    expect(($this->row)())->review_stopped_for->toBeNull()->review_rounds->toBeNull();

    pressLoop($this, 'fix_all')->assertRedirect();
    Queue::assertPushed(AdvanceReviewLoopJob::class);

});

it('refuses continue while the usage limit has not reset', function (): void {
    YakTask::factory()->create(['mode' => 'review', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHour()]);
    $this->review->delete();

    pressLoop($this, 'continue')->assertStatus(422)->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'Claude is at its usage limit'));
});

it('starts a review of the head through a queued job and refuses while one runs', function (): void {
    pressLoop($this, 'review')->assertRedirect();
    Queue::assertPushed(StartReviewOfHeadJob::class, fn (StartReviewOfHeadJob $job): bool => $job->pullRequestUrl === 'https://github.com/acme/app/pull/214');
});

it('refuses a new review while one is queued or running', function (): void {
    YakTask::factory()->create(['mode' => 'review', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Running]);

    pressLoop($this, 'review')->assertStatus(422)->assertJsonPath('message', 'A review of this pull request is already running.');
    Queue::assertNotPushed(StartReviewOfHeadJob::class);
});

it('shows the pressed request and the choice on the item of the tab', function (): void {
    ReviewAddressItem::query()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $this->key, 'kind' => 'finding', 'source' => 'yak', 'summary' => 'Export loads every row.', 'status' => 'fixed', 'sha' => 'b72d4f1', 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id, 'choice' => ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]]]);
    pressItem($this, 'option', ['option' => 'Chunk it'])->assertRedirect();

    $item = collect(ThreadReviewTabData::for($this->thread, $this->jane, app(ThreadReviews::class)->forThread($this->thread), false)[0]['items'])->firstWhere('key', $this->key);

    expect($item['request'])->toBe(['kind' => 'option', 'option' => 'Chunk it', 'byName' => 'Jane Cooper', 'canUndo' => true])
        ->and($item['choice']['label'])->toBe('Stream it');
});

it('stores the choice Yak gives with mark_review_item', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running', 'started_at' => now()]);
    app(ReviewAddressItems::class)->syncPlan($this->thread, $run, app(ReviewAddressItems::class)->openItems($this->thread));

    $item = app(ReviewAddressItems::class)->mark($this->thread, $this->key, 'fixed', 'b72d4f1', 'Streams the rows.', false, ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.'], ['label' => '', 'description' => 'dropped']]]);

    expect($item->refresh()->choice)->toBe(['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]]);
});

it('makes no outside call in the request', function (): void {
    pressItem($this, 'fix')->assertRedirect();
    pressItem($this, 'dismiss')->assertRedirect();
    pressLoop($this, 'fix_all')->assertRedirect();

    Http::assertNothingSent();
});
