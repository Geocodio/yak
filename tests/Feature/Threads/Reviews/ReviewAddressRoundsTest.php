<?php

use App\Channels\GitHub\AppService;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\ThreadReviewAddressData;
use App\Jobs\Threads\FinishAddressRoundJob;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Jobs\Threads\RerequestTeammatesJob;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\ReviewCoverage;
use App\Services\ReviewFindings\ReferencedLines;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressRounds;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadReviews;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    useGitHubAppKey();
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running', 'started_at' => now()]);
    PrTeammateReview::factory()->create(['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'state' => 'changes_requested']);
});

/** @param array<string, mixed> $attributes */
function planItem(PrReviewFinding $finding, TaskRun $run, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => $run->thread_id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $finding->pr_url, 'item_key' => "finding:{$finding->id}", ...$attributes]);
}

function finishRound(object $test, ?string $sha = 'b72d4f1000'): ReviewAddressRound
{
    $row = app(ThreadReviews::class)->rowFor($test->thread, 214);

    return app(ReviewAddressRounds::class)->finish($test->thread, $test->run, $test->jane, $row, $sha, true);
}

it('runs the next round of a quick review too when every fix was Yak\'s own suggestion', function (): void {
    Queue::fake();
    PrTeammateReview::query()->delete();
    $this->review->update(['risk_assessment' => ['risk' => 'low']]);
    planItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);

    expect(finishRound($this))->state->toBe('requested')->tier->toBe('quick');
});

it('runs the next round of a careful review even when every fix was Yak\'s own suggestion', function (): void {
    Queue::fake();
    planItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);

    expect(finishRound($this))->state->toBe('requested')->tier->toBe('careful')->teammates->toBe(['priya-shah']);
});

it('runs the next round when one fix was written by Yak, or on an approval repository', function (): void {
    Queue::fake();
    planItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);
    planItem(addressFinding($this->review, 'should_fix'), $this->run, ['status' => 'fixed', 'as_suggested' => false]);

    expect(finishRound($this)->state)->toBe('requested');

    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    planItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);
    Repository::query()->where('slug', 'acme/app')->update(['approval_level' => 3]);

    expect(finishRound($this)->state)->toBe('requested');
});

it('posts the replies on Yak\'s own threads, records them on the comment rows, resolves the won\'t-fix thread and starts the next round', function (): void {
    $fixed = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    $declined = addressFinding($this->review, 'consider', ['start_line' => 2, 'line_number' => 3], githubCommentId: 7002);
    planItem($fixed, $this->run, ['status' => 'fixed', 'why' => 'Streams the rows now.', 'sha' => 'b72d4f1000']);
    planItem($declined, $this->run, ['status' => 'wont_fix', 'why' => 'The name matches the other exports.', 'sha' => 'b72d4f1000']);
    $file = "<?php\nclass UsageCsv\n{\n}\n";
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214/comments/7001/replies' => Http::response(['id' => 9001], 201),
        'api.github.com/repos/acme/app/pulls/214/comments/7002/replies' => Http::response(['id' => 9002], 201),
        'api.github.com/repos/acme/app/contents/*' => Http::response($file),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'closed']),
        'api.github.com/graphql' => fn (Request $request) => str_contains($request['query'], 'resolveReviewThread(')
            ? Http::response(['data' => ['resolveReviewThread' => ['thread' => ['id' => 'T2']]]])
            : Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [
                ['id' => 'T1', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 7001]]]],
                ['id' => 'T2', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 7002]]]],
            ]]]]]]),
    ]);
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishRound($this);
    $actionRun = ActionRuns::latest($this->thread, "address-round:{$round->id}");

    (new FinishAddressRoundJob($actionRun->id, $round->id))->handle();

    expect($actionRun->refresh()->status)->toBe('done');
    expect($fixed->comment->refresh())->resolution_reply_github_id->toBe(9001)->resolution_status->toBe('fixed');
    expect($declined->refresh())->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->lines_hash->toBe(ReferencedLines::hash($file, 2, 3));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/comments/7001/replies') && $request['body'] === 'Fixed in b72d4f1: Streams the rows now.');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/comments/7002/replies') && $request['body'] === 'Not fixing this: The name matches the other exports.');
    $resolved = Http::recorded(fn (Request $request): bool => str_contains((string) ($request['query'] ?? ''), 'resolveReviewThread('))->map(fn (array $pair): string => $pair[0]['variables']['threadId'])->values()->all();
    expect($resolved)->toBe(['T2']);
});

/**
 * Fakes GitHub for the replies of one round and runs the finishing job once.
 *
 * @return array<string, string> the reply bodies by comment id
 */
function sentReplies(object $test, ReviewAddressRound $round): array
{
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214/comments/*/replies' => Http::response(['id' => 9001], 201),
        'api.github.com/repos/acme/app/contents/*' => Http::response("<?php\n"),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'closed']),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => []]]]]]),
    ]);
    $actionRun = ActionRuns::latest($test->thread, "address-round:{$round->id}");
    (new FinishAddressRoundJob($actionRun->id, $round->id))->handle();

    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/replies'))
        ->mapWithKeys(fn (array $pair): array => [basename(dirname($pair[0]->url())) => $pair[0]['body']])->all();
}

function replyItems(object $test, string $sha = 'b72d4f1000'): array
{
    Queue::fake([FinishAddressRoundJob::class]);
    $fixed = addressFinding($test->review, 'must_fix', [], githubCommentId: 7001);
    $declined = addressFinding($test->review, 'consider', ['start_line' => 2, 'line_number' => 3], githubCommentId: 7002);
    planItem($fixed, $test->run, ['status' => 'fixed', 'why' => 'Reads from the acme-internal-ledger now.', 'reply_body' => 'Moved off the acme-internal-ledger.', 'reply_status' => 'ready', 'sha' => $sha]);
    planItem($declined, $test->run, ['status' => 'wont_fix', 'why' => 'The acme-internal-ledger needs it.', 'reply_body' => 'Not changing acme-internal-ledger.', 'sha' => $sha]);
    $fixedThread = PrTeammateReviewThread::factory()->create(['pr_url' => $test->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'github_comment_id' => 5501]);
    $declinedThread = PrTeammateReviewThread::factory()->create(['pr_url' => $test->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'github_comment_id' => 5502]);
    $teammate = ['thread_id' => $test->thread->id, 'task_run_id' => $test->run->id, 'pr_url' => $test->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_status' => 'ready', 'sha' => $sha];
    ReviewAddressItem::factory()->create([...$teammate, 'item_key' => "thread:{$fixedThread->id}", 'status' => 'fixed', 'why' => 'Uses the acme-internal-ledger.', 'reply_body' => 'Now through the acme-internal-ledger.']);
    ReviewAddressItem::factory()->create([...$teammate, 'item_key' => "thread:{$declinedThread->id}", 'status' => 'wont_fix', 'reply_body' => 'Staying as it is.']);

    return [$fixedThread, $declinedThread];
}

it('closes the earlier copies of a finding that Yak decided not to fix, and answers only the last one', function (?string $request): void {
    Queue::fake([FinishAddressRoundJob::class]);
    $earlier = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    $later = addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $earlier->id], githubCommentId: 7002);
    planItem($later, $this->run, ['status' => 'wont_fix', 'request' => $request, 'why' => 'Decided to leave it.', 'sha' => 'b72d4f1000']);

    $bodies = sentReplies($this, finishRound($this));

    expect(array_map(strval(...), array_keys($bodies)))->toBe(['7002'])
        ->and($later->refresh()->resolution_status)->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->and($earlier->refresh())->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->comment->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX);
})->with(['by itself' => [null], 'after a revert' => ['revert']]);

it('posts only fixed sentences in a limited thread, whatever reason the item holds', function (): void {
    DB::table('threads')->where('id', $this->thread->id)->update(['has_public_repo_limits' => true]);
    replyItems($this);

    $bodies = sentReplies($this, finishRound($this));

    expect($bodies)->toEqual(['7001' => 'Fixed in b72d4f1.', '7002' => 'Not fixing this.', '5501' => 'Fixed in b72d4f1.']);
    expect(ReviewAddressItem::query()->where('item_key', 'like', 'thread:%')->where('status', 'wont_fix')->sole()->reply_status)->toBe('ready');
});

it('counts a repository that became public after the turn as public', function (): void {
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);
    replyItems($this);

    expect(sentReplies($this, finishRound($this)))->toEqual(['7001' => 'Fixed in b72d4f1.', '7002' => 'Not fixing this.', '5501' => 'Fixed in b72d4f1.']);
});

it('posts "Fixed." for an item whose sha is not a commit, in every repository', function (): void {
    DB::table('threads')->where('id', $this->thread->id)->update(['has_public_repo_limits' => true]);
    replyItems($this, 'not-a-sha; DROP');

    expect(sentReplies($this, finishRound($this, null)))->toEqual(['7001' => 'Fixed.', '7002' => 'Not fixing this.', '5501' => 'Fixed.']);
});

it('posts the reason in a private repository, to Yak\'s own threads and to a teammate, and a teammate hears a fix once', function (): void {
    replyItems($this);
    $round = finishRound($this);

    expect(sentReplies($this, $round))->toEqual([
        '7001' => 'Moved off the acme-internal-ledger.',
        '7002' => 'Not changing acme-internal-ledger.',
        '5501' => 'Now through the acme-internal-ledger.',
    ]);

    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response([], 201)]);
    $actionRun = ActionRuns::latest($this->thread, "address-round:{$round->id}");
    (new FinishAddressRoundJob($actionRun->id, $round->id))->handle();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/replies'));
    expect(ReviewAddressItem::query()->where('kind', ReviewAddressItem::KIND_TEAMMATE_THREAD)->where('status', 'wont_fix')->sole()->reply_status)->toBe('ready');
});

it('posts a teammate reply as the app, naming who decided, and keeps the text when GitHub refuses', function (): void {
    $teammateThread = PrTeammateReviewThread::factory()->create(['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'github_comment_id' => 5501]);
    $item = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'item_key' => "thread:{$teammateThread->id}", 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_body' => 'Switched to the shared header list.', 'reply_status' => 'ready']);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214/comments/5501/replies' => Http::sequence()->push(['message' => 'no'], 422)->push(['id' => 6601], 201)]);
    Queue::fake();

    $this->actingAs($this->jane)->post(route('threads.review-items.reply.post', [$this->thread, $item]))->assertRedirect();
    Queue::assertPushed(PostReviewReplyJob::class);
    $actionRun = ActionRuns::latest($this->thread, PostReviewReplyJob::kind($item->id));

    (new PostReviewReplyJob($actionRun->id, $item->id, $this->jane->id))->handle();

    expect($actionRun->refresh())->status->toBe('failed')->and($actionRun->message)->toBe(PostReviewReplyJob::REFUSED);
    expect($item->refresh())->reply_status->toBe('failed')->reply_body->toBe('Switched to the shared header list.');

    $retry = ActionRuns::start($this->thread, PostReviewReplyJob::kind($item->id), $this->jane);
    (new PostReviewReplyJob($retry->id, $item->id, $this->jane->id))->handle();

    expect($item->refresh())->reply_status->toBe('posted')->reply_github_id->toBe(6601);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), '_Decided by Jane Cooper in Yak._'));
});

it('fails the finishing run on a GitHub error instead of reading the pull request as closed', function (): void {
    Queue::fake([FinishAddressRoundJob::class]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['message' => 'boom'], 500)]);
    $round = finishRound($this);
    $actionRun = ActionRuns::latest($this->thread, "address-round:{$round->id}");

    (new FinishAddressRoundJob($actionRun->id, $round->id))->handle();

    expect($actionRun->refresh()->status)->toBe('failed')
        ->and($round->refresh()->state)->toBe('requested');
});

it('asks the teammates again once the next round has no must-fix, or at once with a note after the usage limit', function (): void {
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishRound($this);
    $round->update(['created_at' => now()->subMinute()]);
    $review = fn (array $attributes): YakTask => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->review->pr_url, ...$attributes]);

    Queue::fake([RerequestTeammatesJob::class]);
    $mustFix = addressFinding($this->review, 'must_fix');
    app(ReviewAddressRounds::class)->reviewEnded($review(['status' => TaskStatus::Success]));
    Queue::assertNothingPushed();
    expect($round->refresh()->state)->toBe('done');

    $round->update(['state' => 'requested']);
    $mustFix->update(['resolution_status' => 'fixed']);
    app(ReviewAddressRounds::class)->reviewEnded($review(['status' => TaskStatus::Success]));
    Queue::assertPushed(RerequestTeammatesJob::class, fn (RerequestTeammatesJob $job): bool => $job->roundId === $round->id && ! $job->isAfterUsageLimit);

    $mustFix->update(['resolution_status' => null]);
    app(ReviewAddressRounds::class)->reviewEnded($review(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit]));
    Queue::assertPushed(RerequestTeammatesJob::class, fn (RerequestTeammatesJob $job): bool => $job->isAfterUsageLimit);

    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214/requested_reviewers' => Http::response([], 201), 'api.github.com/repos/acme/app/issues/214/comments' => Http::response(['id' => 1], 201)]);
    (new RerequestTeammatesJob($round->id, true))->handle(app(AppService::class));

    expect($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers') && $request['reviewers'] === ['priya-shah']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/214/comments') && str_contains((string) ($request->data()['body'] ?? ''), 'usage limit'));
});

it('asks the teammates again when the round only merged the default branch, so no review ends it', function (): void {
    $this->mock(ReviewCoverage::class)->shouldReceive('coversHead')->andReturnTrue();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'open', 'number' => 214, 'html_url' => $this->review->pr_url, 'head' => ['sha' => 'b72d4f1000', 'ref' => 'fix'], 'base' => ['sha' => 'a1', 'ref' => 'main'], 'user' => ['login' => 'jane', 'id' => 5150]]),
        'api.github.com/repos/acme/app/pulls/214/requested_reviewers' => Http::response([], 201),
    ]);
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishRound($this);

    (new FinishAddressRoundJob(ActionRuns::latest($this->thread, "address-round:{$round->id}")->id, $round->id))->handle();

    expect($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers') && $request['reviewers'] === ['priya-shah']);
});

it('asks the teammates again instead of starting a round Yak must not review, such as a draft', function (): void {
    planItem(addressFinding($this->review, 'should_fix', [], githubCommentId: 7001), $this->run, ['status' => 'fixed', 'as_suggested' => false, 'sha' => null]);
    $this->jane->update(['github_id' => 5150]);
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'open', 'draft' => true, 'number' => 214, 'html_url' => $this->review->pr_url, 'head' => ['sha' => 'b72d4f1000', 'ref' => 'fix', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'a1', 'ref' => 'main'], 'user' => ['login' => 'jane', 'id' => 5150]]),
        'api.github.com/repos/acme/app/pulls/214/requested_reviewers' => Http::response([], 201),
        'api.github.com/repos/acme/app/pulls/214/comments/*' => Http::response(['id' => 9001], 201),
    ]);
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishRound($this);
    $round->update(['sha' => null]);
    $reviewTasks = YakTask::query()->where('mode', TaskMode::Review)->count();

    (new FinishAddressRoundJob(ActionRuns::latest($this->thread, "address-round:{$round->id}")->id, $round->id))->handle();

    expect(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe($reviewTasks);
    expect($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/replies') && $request['body'] === 'Fixed.');
});

it('saves an edited teammate reply as ready, and refuses one already posted', function (): void {
    $item = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'item_key' => 'thread:1', 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_body' => 'Old text.', 'reply_status' => 'failed', 'reply_error' => 'The review thread is resolved.']);

    $this->actingAs($this->jane)->put(route('threads.review-items.reply.update', [$this->thread, $item]), ['body' => 'New text.'])->assertRedirect();

    expect($item->refresh())->reply_body->toBe('New text.')->reply_status->toBe('ready')->reply_error->toBeNull();

    $item->update(['reply_status' => 'posted']);
    $this->actingAs($this->jane)->put(route('threads.review-items.reply.update', [$this->thread, $item]), ['body' => 'Too late.'])->assertStatus(422);

    expect($item->refresh()->reply_body)->toBe('New text.');
});

/** What GitHub shows as the head while a round waits for its push. */
function runRound(object $test, ReviewAddressRound $round, string $head): void
{
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['number' => 214, 'state' => 'open', 'html_url' => $test->review->pr_url, 'user' => ['login' => 'jane', 'id' => 1], 'head' => ['sha' => $head, 'ref' => 'yak/export', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'base', 'ref' => 'main']])]);
    (new FinishAddressRoundJob(ActionRuns::latest($test->thread, "address-round:{$round->id}")->id, $round->id))->handle();
}

it('starts the next review only on the commit the turn pushed', function (): void {
    Queue::fake();
    $loop = $this->spy(ReviewLoop::class);
    $round = finishRound($this, 'b72d4f1000');

    runRound($this, $round, $this->review->commit_sha_reviewed);
    $loop->shouldNotHaveReceived('startReview');
    Queue::assertPushed(FinishAddressRoundJob::class, fn (FinishAddressRoundJob $job): bool => $job->delay === 10);
    expect(ActionRuns::latest($this->thread, "address-round:{$round->id}")->status)->toBe('pending');
});

it('reviews the pushed commit as soon as GitHub shows it', function (): void {
    Queue::fake();
    $loop = $this->spy(ReviewLoop::class);
    $round = finishRound($this, 'b72d4f1000');

    runRound($this, $round, 'b72d4f1000000000000000000000000000000000');

    $loop->shouldHaveReceived('startReview')->once()->withArgs(fn (Repository $repository, array $pullRequest): bool => str_starts_with($pullRequest['head']['sha'], 'b72d4f1000'));
    expect(ActionRuns::latest($this->thread, "address-round:{$round->id}")->status)->toBe('done');
});

it('never reads the reviewed commit again when no push showed up, and reviews another new one', function (bool $isReviewed): void {
    Queue::fake();
    $loop = $this->spy(ReviewLoop::class);
    $round = finishRound($this, 'd50ae95b3');
    $this->travel(3)->minutes();

    runRound($this, $round, $isReviewed ? $this->review->commit_sha_reviewed : str_repeat('c', 40));

    $isReviewed ? $loop->shouldNotHaveReceived('startReview') : $loop->shouldHaveReceived('startReview')->once();
    expect($round->refresh()->state)->toBe($isReviewed ? 'done' : 'requested');
})->with(['the reviewed commit' => true, 'a commit on top' => false]);

it('keeps one round when Yak asks for the follow-up twice in a turn', function (): void {
    Queue::fake();
    $first = finishRound($this, 'd50ae95b3');
    $second = finishRound($this, 'b72d4f1000');

    expect($second->id)->toBe($first->id)
        ->and(ReviewAddressRound::query()->sole()->sha)->toBe('b72d4f1000');
});

it('calls only the rounds quick whose turn applied the suggested fixes', function (): void {
    $quickRun = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $quickRun->id, 'intent' => ReviewAddressFlow::INTENT_APPLY]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $this->run->id, 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    foreach ([$this->run->id, $quickRun->id, null] as $runId) {
        ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $runId]);
    }

    expect(array_column(ThreadReviewAddressData::for($this->thread, $this->jane, [])['rounds'], 'isQuick'))->toBe([false, true, false]);
});
