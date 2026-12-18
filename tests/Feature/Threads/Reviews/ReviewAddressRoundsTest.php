<?php

use App\Channels\GitHub\AppService;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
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
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\ReviewFindings\ReferencedLines;
use App\Services\Threads\Reviews\ReviewAddressRounds;
use App\Services\Threads\ThreadReviews;
use Illuminate\Http\Client\Request;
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

function finishRound(object $test): ReviewAddressRound
{
    $row = app(ThreadReviews::class)->rowFor($test->thread, 214);

    return app(ReviewAddressRounds::class)->finish($test->thread, $test->run, $test->jane, $row, 'b72d4f1000', true);
}

it('skips the next round of a quick review when every fix was Yak\'s own suggestion applied as written', function (): void {
    Queue::fake();
    PrTeammateReview::query()->delete();
    $this->review->update(['risk_assessment' => ['risk' => 'low']]);
    planItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);

    expect(finishRound($this))->state->toBe('skipped')->tier->toBe('quick');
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
