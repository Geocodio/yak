<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadReviewTabData;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\DismissReviewItemJob;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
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

    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    pressLoop($this, 'continue')->assertRedirect();

    expect(($this->row)())->review_stopped_for->toBeNull()->review_rounds->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
});

it('starts the loop on fix_all', function (): void {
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

it('lets a person overrule Yak on an item it left', function (string $status): void {
    $this->finding->update(['resolution_status' => 'wont_fix']);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $this->key, 'status' => $status, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed'])->id]);

    pressItem($this, 'fix')->assertRedirect();

    expect(ReviewAddressItem::query()->latest('id')->first())->request->toBe('fix')->status->toBe('queued')
        ->and(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->toBe('fix');
})->with(['wont_fix', 'handled', 'skipped']);

it('stores a press in the main thread on the sub-thread that holds the pull request', function (): void {
    $parent = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app']);
    $this->thread->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

    $this->actingAs($this->jane)->postJson(route('threads.review-items', $parent), ['repo' => 'acme/app', 'number' => 214, 'key' => $this->key, 'action' => 'fix'])->assertRedirect();

    expect(ReviewAddressItem::query()->sole()->thread_id)->toBe($this->thread->id);
});

it('refuses a review while Yak fixes', function (): void {
    ($this->row)()->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id]);

    pressLoop($this, 'review')->assertStatus(422);
    Queue::assertNotPushed(StartReviewOfHeadJob::class);
});

it('reviews a draft when a person asks, and leaves it alone until then', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['number' => 214, 'html_url' => 'https://github.com/acme/app/pull/214', 'state' => 'open', 'draft' => true, 'title' => 'Export', 'body' => '', 'user' => ['login' => 'yak[bot]', 'type' => 'Bot'], 'head' => ['sha' => 'c93e5a2000000000000000000000000000000000', 'ref' => 'yak/fix-214', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'b0', 'ref' => 'main', 'repo' => ['full_name' => 'acme/app']]])]);
    useGitHubAppKey();
    $this->finding->update(['resolution_status' => 'fixed']);
    ($this->row)()->update(['pull_request_head_sha' => 'c93e5a2000000000000000000000000000000000']);
    $this->travel(1)->hours();
    $reviews = fn (): int => YakTask::query()->where('mode', 'review')->count();
    $before = $reviews();

    expect(app(ReviewLoop::class)->advance('https://github.com/acme/app/pull/214'))->toBeNull()
        ->and(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'none', 'reason' => 'skipped'])
        ->and($reviews())->toBe($before);

    pressLoop($this, 'review')->assertRedirect();
    app()->call([new StartReviewOfHeadJob('https://github.com/acme/app/pull/214'), 'handle']);

    expect($reviews())->toBe($before + 1);
});

it('answers and resolves the review thread of a dismissed finding once, with fixed words in a public repository', function (bool $isPublic, string $expected): void {
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => $isPublic ? 'public' : 'private']);
    $finding = addressFinding($this->review, 'should_fix', [], 9001);
    useGitHubAppKey();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/contents/*' => Http::response(['content' => base64_encode("one\ntwo\nthree\n"), 'encoding' => 'base64']),
        'api.github.com/repos/acme/app/pulls/214/comments/9001/replies' => Http::response(['id' => 9100]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]]]),
    ]);
    pressItem($this, 'dismiss', ['key' => "finding:{$finding->id}"])->assertRedirect();
    $item = ReviewAddressItem::query()->sole();

    app()->call([new DismissReviewItemJob($item->id), 'handle']);
    app()->call([new DismissReviewItemJob($item->id), 'handle']);

    $replies = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/comments/9001/replies'));
    expect($replies)->toHaveCount(1)->and($replies->first()[0]['body'])->toBe($expected)
        ->and($item->refresh()->reply_status)->toBe('posted')
        ->and($finding->refresh()->resolution_status)->toBe('wont_fix');
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/graphql'));
})->with([[false, 'Not fixing this: decided in the thread.'], [true, 'Not fixing this.']]);

it('keeps a stop when a person dismisses one of several stuck items, and lifts it with the last', function (): void {
    $other = addressFinding($this->review, 'should_fix');
    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);

    pressItem($this, 'dismiss')->assertRedirect();
    expect(($this->row)())->review_stopped_for->toBe('rounds')->review_rounds->toBe(8);

    pressItem($this, 'dismiss', ['key' => "finding:{$other->id}"])->assertRedirect();
    expect(($this->row)())->review_stopped_for->toBeNull()->review_rounds->toBe(8);
});

it('closes the earlier copies of a dismissed finding with it, and lists the problem once', function (): void {
    $earlier = addressFinding($this->review, 'should_fix', [], 9001);
    $later = addressFinding($this->review, 'should_fix', ['repeats_finding_id' => $earlier->id], 9002);
    useGitHubAppKey();
    $thread = fn (string $id, int $commentId): array => ['id' => $id, 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => $commentId]]]];
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/contents/*' => Http::response(['content' => base64_encode("one\ntwo\nthree\n"), 'encoding' => 'base64']),
        'api.github.com/repos/acme/app/pulls/214/comments/9002/replies' => Http::response(['id' => 9100]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [$thread('T1', 9001), $thread('T2', 9002)], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]]]),
    ]);
    pressItem($this, 'dismiss', ['key' => "finding:{$later->id}"])->assertRedirect();

    app()->call([new DismissReviewItemJob(ReviewAddressItem::query()->sole()->id), 'handle']);

    $items = collect(ThreadReviewTabData::for($this->thread, $this->jane, app(ThreadReviews::class)->forThread($this->thread), false)[0]['items'])->pluck('state', 'key');
    expect($earlier->refresh())->resolution_status->toBe('wont_fix')->comment->resolution_status->toBe('wont_fix')
        ->and($later->refresh()->resolution_status)->toBe('wont_fix')
        ->and($items->all())->toBe([$this->key => 'open', "finding:{$later->id}" => 'wont_fix']);
    foreach (['T1', 'T2'] as $id) {
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/graphql') && str_contains($request->body(), "\"{$id}\""));
    }
});

it('marks the comment of a dismissed finding too when the file cannot be read, so it no longer holds the approval', function (): void {
    $finding = addressFinding($this->review, 'should_fix', [], 9001);
    useGitHubAppKey();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/contents/*' => Http::response([], 500),
        'api.github.com/repos/acme/app/pulls/214/comments/9001/replies' => Http::response(['id' => 9100]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]]]),
    ]);
    pressItem($this, 'dismiss', ['key' => "finding:{$finding->id}"])->assertRedirect();

    app()->call([new DismissReviewItemJob(ReviewAddressItem::query()->sole()->id), 'handle']);

    expect($finding->refresh()->resolution_status)->toBe('wont_fix')->and($finding->comment->resolution_status)->toBe('wont_fix');
});

it('says what a press on an item does', function (string $action, string $words): void {
    pressItem($this, $action)->assertSessionHas('success', $words);
})->with([['dismiss', 'Yak will not fix it.'], ['fix', 'Yak will take it up.']]);
