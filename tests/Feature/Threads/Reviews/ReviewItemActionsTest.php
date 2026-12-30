<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadReviewAddressData;
use App\Http\Resources\ThreadReviewTabData;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\DismissReviewItemJob;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

const REVIEW_STREAM_CHOICE = ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]];

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->finding = addressFinding($this->review, 'should_fix');
    $this->key = "finding:{$this->finding->id}";
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_number', 214)->firstOrFail();
});

/** @param array<string, mixed> $body */
function pressReviewItem(object $test, string $action, array $body = [])
{
    return test()->actingAs($test->jane)->postJson(route('threads.review-items', $test->thread), ['repo' => 'acme/app', 'number' => 214, 'key' => $test->key, 'action' => $action, ...$body]);
}

function pressReviewLoop(object $test, string $action)
{
    return test()->actingAs($test->jane)->postJson(route('threads.review-loop', $test->thread), ['repo' => 'acme/app', 'number' => 214, 'action' => $action]);
}

/** @param array<string, mixed> $attributes */
function settledReviewItem(object $test, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => $test->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $test->key, 'status' => 'fixed', 'task_run_id' => TaskRun::factory()->create(['thread_id' => $test->thread->id, 'turn_state' => 'completed'])->id, ...$attributes]);
}

it('writes one queued request with the person, wakes the loop, and takes it back on a dismiss', function (): void {
    pressReviewItem($this, 'fix')->assertRedirect()->assertSessionHas('success', 'Yak will take it up.');
    pressReviewItem($this, 'fix')->assertRedirect();

    expect(ReviewAddressItem::query()->sole())->request->toBe('fix')->status->toBe('queued')->requested_by_user_id->toBe($this->jane->id)->task_run_id->toBeNull()->item_key->toBe($this->key);
    Queue::assertPushed(AdvanceReviewLoopJob::class, fn (AdvanceReviewLoopJob $job): bool => $job->pullRequestUrl === 'https://github.com/acme/app/pull/214');

    pressReviewItem($this, 'dismiss')->assertRedirect()->assertSessionHas('success', 'Yak will not fix it.');

    $row = ReviewAddressItem::query()->sole();
    expect($row)->status->toBe('wont_fix')->request->toBeNull()
        ->and(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('fix');
    Queue::assertPushed(DismissReviewItemJob::class, fn (DismissReviewItemJob $job): bool => $job->itemId === $row->id);

    pressReviewItem($this, 'dismiss')->assertStatus(422);
});

it('lets a person undo a queued request and refuses one Yak has started', function (): void {
    pressReviewItem($this, 'fix')->assertRedirect();
    pressReviewItem($this, 'undo')->assertRedirect();
    expect(ReviewAddressItem::query()->count())->toBe(0);

    pressReviewItem($this, 'fix')->assertRedirect();
    ReviewAddressItem::query()->update(['task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id]);

    pressReviewItem($this, 'undo')->assertStatus(422)->assertJsonPath('message', 'Yak has already started on this item.');
    expect(ReviewAddressItem::query()->count())->toBe(1);
});

it('reverts only a fix with a commit and picks an option only where Yak made a choice', function (): void {
    pressReviewItem($this, 'revert')->assertStatus(422)->assertJsonPath('message', 'Only a fix with a commit can be reverted.');
    pressReviewItem($this, 'option', ['option' => 'Chunk it'])->assertStatus(422);
    settledReviewItem($this, ['sha' => 'b72d4f1', 'choice' => REVIEW_STREAM_CHOICE]);

    pressReviewItem($this, 'option', ['option' => 'Cache it'])->assertStatus(422);
    pressReviewItem($this, 'option', ['option' => 'Chunk it'])->assertRedirect();

    expect(ReviewAddressItem::query()->latest('id')->first())->request->toBe('option:Chunk it')->sha->toBe('b72d4f1')->task_run_id->toBeNull();
    pressReviewItem($this, 'revert')->assertStatus(422)->assertJsonPath('message', 'Another request waits for this item. Undo it first.');

    $item = collect(ThreadReviewTabData::for($this->thread, $this->jane, app(ThreadReviews::class)->forThread($this->thread), false)[0]['items'])->firstWhere('key', $this->key);
    expect($item['request'])->toBe(['kind' => 'option', 'option' => 'Chunk it', 'byName' => 'Jane Cooper', 'canUndo' => true])
        ->and($item['choice']['label'])->toBe('Stream it');
});

it('stores the choice Yak gives when it marks an item, without options that have no label', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running', 'started_at' => now()]);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));

    $item = $items->mark($this->thread, $this->key, 'fixed', 'b72d4f1', 'Streams the rows.', false, [...REVIEW_STREAM_CHOICE, 'options' => [...REVIEW_STREAM_CHOICE['options'], ['label' => '', 'description' => 'dropped']]]);

    expect($item->refresh()->choice)->toBe(REVIEW_STREAM_CHOICE);
});

it('lifts a stop on continue, starts the loop on fix_all and refuses what cannot go on', function (): void {
    pressReviewLoop($this, 'continue')->assertStatus(422)->assertJsonPath('message', 'Yak is not stopped.');
    pressReviewLoop($this, 'fix_all')->assertRedirect();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
    Queue::fake();

    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    pressReviewLoop($this, 'continue')->assertRedirect();

    expect(($this->row)())->review_stopped_for->toBeNull()->review_rounds->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
});

it('refuses continue while the usage limit has not reset', function (): void {
    YakTask::factory()->create(['mode' => 'review', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHour()]);
    $this->review->delete();

    pressReviewLoop($this, 'continue')->assertStatus(422)->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'Claude is at its usage limit'));
});

it('starts a review of the head through a job, and refuses while one runs or Yak fixes', function (): void {
    pressReviewLoop($this, 'review')->assertRedirect();
    Queue::assertPushed(StartReviewOfHeadJob::class, fn (StartReviewOfHeadJob $job): bool => $job->pullRequestUrl === 'https://github.com/acme/app/pull/214');
    Queue::fake();

    ($this->row)()->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id]);
    pressReviewLoop($this, 'review')->assertStatus(422);

    ($this->row)()->update(['review_fix_run_id' => null]);
    YakTask::factory()->create(['mode' => 'review', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Running]);
    pressReviewLoop($this, 'review')->assertStatus(422)->assertJsonPath('message', 'A review of this pull request is already running.');

    Queue::assertNotPushed(StartReviewOfHeadJob::class);
});

it('lets a person overrule Yak on an item it left', function (): void {
    $this->finding->update(['resolution_status' => 'wont_fix']);

    foreach (['wont_fix', 'handled', 'skipped'] as $status) {
        DB::beginTransaction();
        settledReviewItem($this, ['status' => $status]);

        pressReviewItem($this, 'fix')->assertRedirect();

        expect(ReviewAddressItem::query()->latest('id')->first())->request->toBe('fix', $status)->status->toBe('queued', $status)
            ->and(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->toBe('fix', $status);
        DB::rollBack();
    }
});

it('stores a press in the main thread on the sub-thread that holds the pull request', function (): void {
    $parent = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app']);
    $this->thread->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

    $this->actingAs($this->jane)->postJson(route('threads.review-items', $parent), ['repo' => 'acme/app', 'number' => 214, 'key' => $this->key, 'action' => 'fix'])->assertRedirect();

    expect(ReviewAddressItem::query()->sole()->thread_id)->toBe($this->thread->id);
});

it('reviews a draft when a person asks, and leaves it alone until then', function (): void {
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/git/commits/*' => Http::response(['parents' => [['sha' => 'b0']]]), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['number' => 214, 'html_url' => 'https://github.com/acme/app/pull/214', 'state' => 'open', 'draft' => true, 'title' => 'Export', 'body' => '', 'user' => ['login' => 'yak[bot]', 'type' => 'Bot'], 'head' => ['sha' => 'c93e5a2000000000000000000000000000000000', 'ref' => 'yak/fix-214', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'b0', 'ref' => 'main', 'repo' => ['full_name' => 'acme/app']]])]);
    $this->finding->update(['resolution_status' => 'fixed']);
    ($this->row)()->update(['pull_request_head_sha' => 'c93e5a2000000000000000000000000000000000']);
    $this->travel(1)->hours();
    $reviews = fn (): int => YakTask::query()->where('mode', 'review')->count();
    $before = $reviews();

    expect(app(ReviewLoop::class)->advance('https://github.com/acme/app/pull/214'))->toBeNull()
        ->and(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'none', 'reason' => 'skipped'])
        ->and($reviews())->toBe($before);

    pressReviewLoop($this, 'review')->assertRedirect();
    app()->call([new StartReviewOfHeadJob('https://github.com/acme/app/pull/214'), 'handle']);

    expect($reviews())->toBe($before + 1);
});

/**
 * GitHub for the job of a dismissed finding.
 *
 * @param  array<string, int>  $threads  the comment id of each review thread
 */
function fakeDismissGitHub(int $comment, array $threads = [], int $contentsStatus = 200): void
{
    useGitHubAppKey();
    $nodes = array_map(fn (string $id, int $commentId): array => ['id' => $id, 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => $commentId]]]], array_keys($threads), $threads);
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/contents/*' => Http::response(['content' => base64_encode("one\ntwo\nthree\n"), 'encoding' => 'base64'], $contentsStatus),
        "api.github.com/repos/acme/app/pulls/214/comments/{$comment}/replies" => Http::response(['id' => 9100]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]]]),
    ]);
}

it('answers and resolves the review thread of a dismissed finding once, with fixed words in a public repository', function (bool $isPublic, string $expected, int $contentsStatus): void {
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => $isPublic ? 'public' : 'private']);
    $finding = addressFinding($this->review, 'should_fix', [], 9001);
    fakeDismissGitHub(9001, contentsStatus: $contentsStatus);
    pressReviewItem($this, 'dismiss', ['key' => "finding:{$finding->id}"])->assertRedirect();
    $item = ReviewAddressItem::query()->sole();

    app()->call([new DismissReviewItemJob($item->id), 'handle']);
    app()->call([new DismissReviewItemJob($item->id), 'handle']);

    $replies = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/comments/9001/replies'));
    expect($replies)->toHaveCount(1)->and($replies->first()[0]['body'])->toBe($expected)
        ->and($item->refresh()->reply_status)->toBe('posted')
        ->and($finding->refresh()->resolution_status)->toBe('wont_fix')
        ->and($finding->comment->resolution_status)->toBe('wont_fix');
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/graphql'));
})->with([
    'private' => [false, 'Not fixing this: decided in the thread.', 200],
    'public' => [true, 'Not fixing this.', 200],
    'the file cannot be read' => [false, 'Not fixing this: decided in the thread.', 500],
]);

it('keeps a stop when a person dismisses one of several stuck items, and lifts it with the last', function (): void {
    $other = addressFinding($this->review, 'should_fix');
    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);

    pressReviewItem($this, 'dismiss')->assertRedirect();
    expect(($this->row)())->review_stopped_for->toBe('rounds')->review_rounds->toBe(8);

    pressReviewItem($this, 'dismiss', ['key' => "finding:{$other->id}"])->assertRedirect();
    expect(($this->row)())->review_stopped_for->toBeNull()->review_rounds->toBe(8);
});

it('closes the earlier copies of a dismissed finding with it, and lists the problem once', function (): void {
    $earlier = addressFinding($this->review, 'should_fix', [], 9001);
    $later = addressFinding($this->review, 'should_fix', ['repeats_finding_id' => $earlier->id], 9002);
    fakeDismissGitHub(9002, ['T1' => 9001, 'T2' => 9002]);
    pressReviewItem($this, 'dismiss', ['key' => "finding:{$later->id}"])->assertRedirect();

    app()->call([new DismissReviewItemJob(ReviewAddressItem::query()->sole()->id), 'handle']);

    $items = collect(ThreadReviewTabData::for($this->thread, $this->jane, app(ThreadReviews::class)->forThread($this->thread), false)[0]['items'])->pluck('state', 'key');
    expect($earlier->refresh())->resolution_status->toBe('wont_fix')->comment->resolution_status->toBe('wont_fix')
        ->and($later->refresh()->resolution_status)->toBe('wont_fix')
        ->and($items->all())->toBe([$this->key => 'open', "finding:{$later->id}" => 'wont_fix']);
    foreach (['T1', 'T2'] as $id) {
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/graphql') && str_contains($request->body(), "\"{$id}\""));
    }
});

/** A question card and a teammate item with a ready reply, on the plan of a running turn. */
function reviewRouteTargets(object $test): array
{
    $run = TaskRun::factory()->create(['thread_id' => $test->thread->id, 'turn_state' => 'running', 'started_at' => now()]);
    $cards = app(ReviewQuestionCards::class);
    $cards->ask($test->thread, null, [['header' => 'Export', 'question' => 'Which way?', 'options' => [['label' => 'Stream it'], ['label' => 'Leave it']]]]);
    $item = ReviewAddressItem::factory()->create(['thread_id' => $test->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => 'thread:1', 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'status' => 'queued', 'reply_body' => 'Ready.', 'reply_status' => 'ready']);

    return [$run, $cards->open($test->thread), $item];
}

it('answers not found, and changes nothing, to a person who may not see the thread or through another thread', function (): void {
    [, $card, $item] = reviewRouteTargets($this);
    $other = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    $this->thread->update(['visibility' => ThreadVisibility::Private]);
    $stranger = User::factory()->create();
    $onTargets = fn (Thread $thread): array => [
        ['putJson', route('threads.review-questions.draft', [$thread, $card]), ['step' => 's1', 'choices' => ['Leave it']]],
        ['postJson', route('threads.review-questions.send', [$thread, $card]), ['version' => 1]],
        ['postJson', route('threads.review-items.take-off', [$thread, $item]), []],
        ['putJson', route('threads.review-items.reply.update', [$thread, $item]), ['body' => 'Changed.']],
        ['postJson', route('threads.review-items.reply.post', [$thread, $item]), []],
    ];
    $attempts = [
        ...array_map(fn (array $attempt): array => [$stranger, ...$attempt], [
            ...$onTargets($this->thread),
            ['postJson', route('threads.reviews.address', $this->thread), ['number' => 214]],
            ['postJson', route('threads.review-items', $this->thread), ['repo' => 'acme/app', 'number' => 214, 'key' => $this->key, 'action' => 'fix']],
            ['postJson', route('threads.review-loop', $this->thread), ['repo' => 'acme/app', 'number' => 214, 'action' => 'fix_all']],
        ]),
        ...array_map(fn (array $attempt): array => [$this->jane, ...$attempt], $onTargets($other)),
        [$this->jane, 'postJson', route('threads.review-items', $this->thread), ['repo' => 'acme/app', 'number' => 999, 'key' => $this->key, 'action' => 'fix']],
    ];

    foreach ($attempts as [$person, $method, $url, $body]) {
        expect($this->actingAs($person)->{$method}($url, $body)->status())->toBe(404, $url);
    }

    expect($card->refresh())->drafts->toBeNull()->state->toBe('open')
        ->and($item->refresh())->status->toBe('queued')->reply_body->toBe('Ready.')->reply_status->toBe('ready')
        ->and(ReviewAddressItem::query()->count())->toBe(1);
    Queue::assertNotPushed(PostReviewReplyJob::class);
    Queue::assertNotPushed(AdvanceReviewLoopJob::class);
});

it('takes a queued item off the plan and tells the running turn', function (): void {
    [$run, , $item] = reviewRouteTargets($this);
    $steered = [];
    $this->partialMock(ThreadTurns::class)->shouldReceive('steer')->andReturnUsing(function ($thread, string $text) use (&$steered) {
        $steered[] = $text;

        return new PendingSteeringMessage;
    });
    $canTakeOff = fn (?User $viewer): bool => ThreadReviewAddressData::for($this->thread, $viewer, [])['plan']['items'][0]['canTakeOff'];
    expect($canTakeOff($this->jane))->toBeTrue()->and($canTakeOff(null))->toBeFalse();
    $run->update(['turn_state' => 'completed']);
    expect($canTakeOff($this->jane))->toBeFalse();
    $run->update(['turn_state' => 'running']);
    $takeOff = fn (ReviewAddressItem $target) => $this->actingAs($this->jane)->post(route('threads.review-items.take-off', [$this->thread, $target]));

    $takeOff($item)->assertSessionHas('success', 'Taken off the plan.');

    expect($item->refresh())->status->toBe('skipped')->taken_off_by_user_id->toBe($this->jane->id)
        ->and($steered)->toBe(['Jane Cooper took thread:1 off the plan. Leave it as it is.'])
        ->and($canTakeOff($this->jane))->toBeFalse();

    $takeOff($item)->assertSessionHas('error', 'Yak has already started on this item.');
    // An item of an earlier turn is taken off without a word to the running one.
    $takeOff(settledReviewItem($this, ['status' => 'queued']))->assertSessionHas('success');
    expect($steered)->toHaveCount(1);
});

it('posts no reply where there is none to post', function (): void {
    [, , $item] = reviewRouteTargets($this);

    foreach ([['reply_body' => null], ['reply_body' => 'x', 'reply_status' => 'posted'], ['reply_status' => 'ready', 'source' => 'yak', 'kind' => ReviewAddressItem::KIND_FINDING]] as $attributes) {
        $item->update($attributes);
        $this->actingAs($this->jane)->postJson(route('threads.review-items.reply.post', [$this->thread, $item]))->assertStatus(422)->assertJsonPath('message', 'There is no reply to post.');
    }

    Queue::assertNotPushed(PostReviewReplyJob::class);
});

it('refuses every review button to a person who can see the thread but may not drive it', function (): void {
    [, $card, $item] = reviewRouteTargets($this);
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
    $routes = [
        ['postJson', route('threads.reviews.address', $this->thread)],
        ['putJson', route('threads.review-questions.draft', [$this->thread, $card])],
        ['postJson', route('threads.review-questions.send', [$this->thread, $card])],
        ['postJson', route('threads.review-items', $this->thread)],
        ['postJson', route('threads.review-loop', $this->thread)],
        ['postJson', route('threads.review-items.take-off', [$this->thread, $item])],
        ['putJson', route('threads.review-items.reply.update', [$this->thread, $item])],
        ['postJson', route('threads.review-items.reply.post', [$this->thread, $item])],
        ['postJson', route('threads.reviews.once', [$this->thread, 214])],
        ['postJson', route('threads.reviews.resume-deep', [$this->thread, 214])],
    ];

    foreach ($routes as [$method, $url]) {
        expect($this->actingAs($this->jane)->{$method}($url)->status())->toBe(403, $url);
    }

    Queue::assertNothingPushed();
});

it('answers not found to a press that names the number of a held pull request under another repository', function (string $route, array $body): void {
    $this->actingAs($this->jane)->postJson(route($route, $this->thread), ['repo' => 'acme/web', 'number' => 214, ...$body])->assertNotFound();

    expect(ReviewAddressItem::query()->count())->toBe(0);
})->with([
    'one item' => ['threads.review-items', ['key' => 'finding:1', 'action' => 'fix']],
    'the whole pull request' => ['threads.review-loop', ['action' => 'fix_all']],
]);
