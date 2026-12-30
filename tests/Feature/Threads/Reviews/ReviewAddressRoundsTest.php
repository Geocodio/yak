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
    Queue::fake();
    Http::fake(['api.github.com/repos/acme/app/git/commits/*' => Http::response(['parents' => [['sha' => 'a1']]])]);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running', 'started_at' => now()]);
    PrTeammateReview::factory()->create(['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'state' => 'changes_requested']);
});

/** @param array<string, mixed> $attributes */
function roundPlanItem(PrReviewFinding $finding, TaskRun $run, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => $run->thread_id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $finding->pr_url, 'item_key' => "finding:{$finding->id}", ...$attributes]);
}

function finishAddressRound(object $test, ?string $sha = 'b72d4f1000'): ReviewAddressRound
{
    return app(ReviewAddressRounds::class)->finish($test->thread, $test->run, $test->jane, app(ThreadReviews::class)->rowFor($test->thread, 214), $sha, true);
}

function runAddressRoundJob(object $test, ReviewAddressRound $round): void
{
    (new FinishAddressRoundJob(ActionRuns::latest($test->thread, "address-round:{$round->id}")->id, $round->id))->handle();
}

/** Fakes GitHub for the replies of one round. The pull request reads as closed, so no next review starts. */
function fakeReplyGitHub(): void
{
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214/comments/*/replies' => fn (Request $request) => Http::response(['id' => (int) basename(dirname($request->url())) + 2000], 201),
        'api.github.com/repos/acme/app/contents/*' => Http::response("<?php\nclass UsageCsv\n{\n}\n"),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'closed']),
        'api.github.com/graphql' => fn (Request $request) => str_contains($request['query'], 'resolveReviewThread(')
            ? Http::response(['data' => ['resolveReviewThread' => ['thread' => ['id' => 'T2']]]])
            : Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [
                ['id' => 'T1', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 7001]]]],
                ['id' => 'T2', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 7002]]]],
            ]]]]]]),
    ]);
}

/** @return array<int|string, string> the reply bodies by comment id */
function postedReplies(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/replies'))
        ->mapWithKeys(fn (array $pair): array => [basename(dirname($pair[0]->url())) => $pair[0]['body']])->all();
}

it('starts the next round with the tier of the review', function (): void {
    PrTeammateReview::query()->update(['state' => 'commented']);
    $this->review->update(['risk_assessment' => ['risk' => 'low']]);
    roundPlanItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);

    expect(finishAddressRound($this))->state->toBe('requested')->tier->toBe('quick');
});

it('runs the next round also when every fix was Yak\'s own suggestion, and keeps one round per turn', function (): void {
    roundPlanItem(addressFinding($this->review, 'consider'), $this->run, ['status' => 'fixed', 'as_suggested' => true]);
    $first = finishAddressRound($this, 'd50ae95b3');

    expect($first)->state->toBe('requested')->tier->toBe('careful')->teammates->toBe(['priya-shah']);

    roundPlanItem(addressFinding($this->review), $this->run, ['status' => 'fixed', 'as_suggested' => false]);
    Repository::query()->where('slug', 'acme/app')->update(['approval_level' => 3]);
    $second = finishAddressRound($this);

    expect($second)->id->toBe($first->id)->state->toBe('requested')
        ->and(ReviewAddressRound::query()->sole()->sha)->toBe('b72d4f1000');
});

it('posts the replies on Yak\'s own threads, records them and resolves only the won\'t-fix thread', function (): void {
    $fixed = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    $declined = addressFinding($this->review, 'consider', ['start_line' => 2, 'line_number' => 3], githubCommentId: 7002);
    roundPlanItem($fixed, $this->run, ['status' => 'fixed', 'why' => 'Streams the rows now.', 'sha' => 'b72d4f1000']);
    roundPlanItem($declined, $this->run, ['status' => 'wont_fix', 'why' => 'The name matches the other exports.', 'sha' => 'b72d4f1000']);
    fakeReplyGitHub();
    $round = finishAddressRound($this);

    runAddressRoundJob($this, $round);

    expect(ActionRuns::latest($this->thread, "address-round:{$round->id}")->status)->toBe('done')
        ->and(postedReplies())->toBe(['7001' => 'Fixed in b72d4f1: Streams the rows now.', '7002' => 'Not fixing this: The name matches the other exports.'])
        ->and($fixed->comment->refresh())->resolution_reply_github_id->toBe(9001)->resolution_status->toBe('fixed')
        ->and($declined->refresh())->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->lines_hash->toBe(ReferencedLines::hash("<?php\nclass UsageCsv\n{\n}\n", 2, 3))
        ->and(Http::recorded(fn (Request $request): bool => str_contains((string) ($request['query'] ?? ''), 'resolveReviewThread('))->map(fn (array $pair): string => $pair[0]['variables']['threadId'])->values()->all())
        ->toBe(['T2']);
});

it('closes the earlier copies of a finding that Yak decided not to fix, and answers only the last one', function (): void {
    $earlier = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    $later = addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $earlier->id], githubCommentId: 7002);
    roundPlanItem($later, $this->run, ['status' => 'wont_fix', 'request' => 'revert', 'why' => 'Decided to leave it.', 'sha' => 'b72d4f1000']);
    fakeReplyGitHub();

    runAddressRoundJob($this, finishAddressRound($this));

    expect(array_keys(postedReplies()))->toBe([7002])
        ->and($later->refresh()->resolution_status)->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->and($earlier->refresh())->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX)
        ->comment->resolution_status->toBe(PrReviewFinding::STATUS_WONT_FIX);
});

/** Two findings of Yak and two teammate threads, one fixed and one declined each, with reasons that must not reach a public place. */
function replyRoundItems(object $test, string $sha = 'b72d4f1000'): void
{
    $fixed = addressFinding($test->review, 'must_fix', [], githubCommentId: 7001);
    $declined = addressFinding($test->review, 'consider', [], githubCommentId: 7002);
    roundPlanItem($fixed, $test->run, ['status' => 'fixed', 'why' => 'Reads from the acme-internal-ledger now.', 'reply_body' => 'Moved off the acme-internal-ledger.', 'reply_status' => 'ready', 'sha' => $sha]);
    roundPlanItem($declined, $test->run, ['status' => 'wont_fix', 'why' => 'The acme-internal-ledger needs it.', 'reply_body' => 'Not changing acme-internal-ledger.', 'sha' => $sha]);
    $teammate = ['thread_id' => $test->thread->id, 'task_run_id' => $test->run->id, 'pr_url' => $test->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_status' => 'ready', 'sha' => $sha];

    foreach ([5501 => ['fixed', 'Now through the acme-internal-ledger.'], 5502 => ['wont_fix', 'Staying as it is.']] as $comment => [$status, $body]) {
        $thread = PrTeammateReviewThread::factory()->create(['pr_url' => $test->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'github_comment_id' => $comment]);
        ReviewAddressItem::factory()->create([...$teammate, 'item_key' => "thread:{$thread->id}", 'status' => $status, 'why' => 'Uses the acme-internal-ledger.', 'reply_body' => $body]);
    }
}

function declinedTeammateReplyStatus(): ?string
{
    return ReviewAddressItem::query()->where('kind', ReviewAddressItem::KIND_TEAMMATE_THREAD)->where('status', 'wont_fix')->sole()->reply_status;
}

it('posts only fixed sentences where the place is public', function (Closure $limit, string $sha, string $fixed): void {
    $limit($this);
    replyRoundItems($this, $sha);
    fakeReplyGitHub();

    runAddressRoundJob($this, finishAddressRound($this, $sha === 'b72d4f1000' ? $sha : null));

    expect(postedReplies())->toEqual(['7001' => $fixed, '7002' => 'Not fixing this.', '5501' => $fixed])
        ->and(declinedTeammateReplyStatus())->toBe('ready');
})->with([
    'a limited thread' => [fn ($test) => DB::table('threads')->where('id', $test->thread->id)->update(['has_public_repo_limits' => true]), 'b72d4f1000', 'Fixed in b72d4f1.'],
    'a repository that became public after the turn' => [fn () => Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']), 'b72d4f1000', 'Fixed in b72d4f1.'],
    'a sha that is not a commit' => [fn ($test) => DB::table('threads')->where('id', $test->thread->id)->update(['has_public_repo_limits' => true]), 'not-a-sha; DROP', 'Fixed.'],
]);

it('posts the reason in a private repository, and a teammate hears a fix once', function (): void {
    replyRoundItems($this);
    fakeReplyGitHub();
    $round = finishAddressRound($this);

    runAddressRoundJob($this, $round);
    expect(postedReplies())->toEqual([
        '7001' => 'Moved off the acme-internal-ledger.',
        '7002' => 'Not changing acme-internal-ledger.',
        '5501' => 'Now through the acme-internal-ledger.',
    ]);

    runAddressRoundJob($this, $round);

    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/replies')))->toHaveCount(3)
        ->and(declinedTeammateReplyStatus())->toBe('ready');
});

it('posts an edited teammate reply as the app naming who decided, and keeps the text when GitHub refuses', function (): void {
    $teammateThread = PrTeammateReviewThread::factory()->create(['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'github_comment_id' => 5501]);
    $item = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'item_key' => "thread:{$teammateThread->id}", 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_body' => 'Old text.', 'reply_status' => 'failed', 'reply_error' => 'The review thread is resolved.']);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214/comments/5501/replies' => Http::sequence()->push(['message' => 'no'], 422)->push(['id' => 6601], 201)]);
    $this->actingAs($this->jane);
    $edit = fn (string $body) => $this->put(route('threads.review-items.reply.update', [$this->thread, $item]), ['body' => $body]);

    $edit('Switched to the shared header list.')->assertRedirect();
    expect($item->refresh())->reply_body->toBe('Switched to the shared header list.')->reply_status->toBe('ready')->reply_error->toBeNull();

    $this->post(route('threads.review-items.reply.post', [$this->thread, $item]))->assertRedirect();
    Queue::assertPushed(PostReviewReplyJob::class);
    $actionRun = ActionRuns::latest($this->thread, PostReviewReplyJob::kind($item->id));
    (new PostReviewReplyJob($actionRun->id, $item->id, $this->jane->id))->handle();

    expect($actionRun->refresh())->status->toBe('failed')->message->toBe(PostReviewReplyJob::REFUSED)
        ->and($item->refresh())->reply_status->toBe('failed')->reply_body->toBe('Switched to the shared header list.');

    $retry = ActionRuns::start($this->thread, PostReviewReplyJob::kind($item->id), $this->jane);
    (new PostReviewReplyJob($retry->id, $item->id, $this->jane->id))->handle();

    expect($item->refresh())->reply_status->toBe('posted')->reply_github_id->toBe(6601);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), '_Decided by Jane Cooper in Yak._'));

    $edit('Too late.')->assertStatus(422);
    expect($item->refresh()->reply_body)->toBe('Switched to the shared header list.');
});

it('fails the finishing run on a GitHub error instead of reading the pull request as closed', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['message' => 'boom'], 500)]);
    $round = finishAddressRound($this);

    runAddressRoundJob($this, $round);

    expect(ActionRuns::latest($this->thread, "address-round:{$round->id}")->status)->toBe('failed')
        ->and($round->refresh()->state)->toBe('requested');
});

it('asks the teammates again once the next round has no must-fix, or with a note after the usage limit', function (): void {
    $round = finishAddressRound($this);
    $round->update(['created_at' => now()->subMinute()]);
    $ended = fn (array $attributes) => app(ReviewAddressRounds::class)->reviewEnded(YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->review->pr_url, ...$attributes]));
    $mustFix = addressFinding($this->review, 'must_fix');

    $ended(['status' => TaskStatus::Success]);
    Queue::assertNotPushed(RerequestTeammatesJob::class);
    expect($round->refresh()->state)->toBe('done');

    $round->update(['state' => 'requested']);
    $mustFix->update(['resolution_status' => 'fixed']);
    $ended(['status' => TaskStatus::Success]);
    Queue::assertPushed(RerequestTeammatesJob::class, fn (RerequestTeammatesJob $job): bool => $job->roundId === $round->id && ! $job->isAfterUsageLimit);

    $mustFix->update(['resolution_status' => null]);
    $ended(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit]);
    Queue::assertPushed(RerequestTeammatesJob::class, fn (RerequestTeammatesJob $job): bool => $job->isAfterUsageLimit);

    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214/requested_reviewers' => Http::response([], 201), 'api.github.com/repos/acme/app/issues/214/comments' => Http::response(['id' => 1], 201)]);
    (new RerequestTeammatesJob($round->id, true))->handle(app(AppService::class));

    expect($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers') && $request['reviewers'] === ['priya-shah']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/214/comments') && str_contains((string) ($request->data()['body'] ?? ''), 'usage limit'));
});

/** @param array<string, mixed> $attributes */
function fakeRoundPullRequest(array $attributes = []): void
{
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'open', 'number' => 214, 'html_url' => 'https://github.com/acme/app/pull/214', 'head' => ['sha' => 'b72d4f1000', 'ref' => 'fix', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'a1', 'ref' => 'main'], 'user' => ['login' => 'jane', 'id' => 5150], ...$attributes]),
        'api.github.com/repos/acme/app/pulls/214/requested_reviewers' => Http::response([], 201),
        'api.github.com/repos/acme/app/pulls/214/comments/*' => Http::response(['id' => 9001], 201),
    ]);
}

it('asks the teammates again when the round only merged the default branch, so no review ends it', function (): void {
    $this->mock(ReviewCoverage::class)->shouldReceive('coversHead')->andReturnTrue();
    fakeRoundPullRequest();
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishAddressRound($this);

    runAddressRoundJob($this, $round);

    expect($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers') && $request['reviewers'] === ['priya-shah']);
});

it('asks the teammates again instead of starting a round Yak must not review, such as a draft', function (): void {
    roundPlanItem(addressFinding($this->review, 'should_fix', [], githubCommentId: 7001), $this->run, ['status' => 'fixed', 'as_suggested' => false, 'sha' => null]);
    $this->jane->update(['github_id' => 5150]);
    fakeRoundPullRequest(['draft' => true]);
    Queue::fake([FinishAddressRoundJob::class]);
    $round = finishAddressRound($this);
    $round->update(['sha' => null]);
    $reviewTasks = YakTask::query()->where('mode', TaskMode::Review)->count();

    runAddressRoundJob($this, $round);

    expect(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe($reviewTasks)
        ->and($round->refresh())->state->toBe('done')->rerequested_at->not->toBeNull()
        ->and(postedReplies())->toBe(['7001' => 'Fixed.']);
});

it('starts the next review only on the commit the turn pushed', function (): void {
    $loop = $this->spy(ReviewLoop::class);
    $head = $this->review->commit_sha_reviewed;
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => function () use (&$head) {
        return Http::response(['number' => 214, 'state' => 'open', 'html_url' => $this->review->pr_url, 'user' => ['login' => 'jane', 'id' => 1], 'head' => ['sha' => $head, 'ref' => 'yak/export', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'base', 'ref' => 'main']]);
    }]);
    $round = finishAddressRound($this);
    $status = fn (): string => ActionRuns::latest($this->thread, "address-round:{$round->id}")->status;

    runAddressRoundJob($this, $round);
    $loop->shouldNotHaveReceived('startReview');
    Queue::assertPushed(FinishAddressRoundJob::class, fn (FinishAddressRoundJob $job): bool => $job->delay === 10);
    expect($status())->toBe('pending');

    $head = 'b72d4f1000000000000000000000000000000000';
    runAddressRoundJob($this, $round);

    $loop->shouldHaveReceived('startReview')->once()->withArgs(fn (Repository $repository, array $pullRequest): bool => $pullRequest['head']['sha'] === $head);
    expect($status())->toBe('done');
});

it('never reads the reviewed commit again when no push showed up, and reviews another new one', function (bool $isReviewed): void {
    $loop = $this->spy(ReviewLoop::class);
    fakeRoundPullRequest(['head' => ['sha' => $isReviewed ? $this->review->commit_sha_reviewed : str_repeat('c', 40), 'ref' => 'fix', 'repo' => ['full_name' => 'acme/app']]]);
    $round = finishAddressRound($this, 'd50ae95b3');
    $this->travel(3)->minutes();

    runAddressRoundJob($this, $round);

    $isReviewed ? $loop->shouldNotHaveReceived('startReview') : $loop->shouldHaveReceived('startReview')->once();
    expect($round->refresh()->state)->toBe($isReviewed ? 'done' : 'requested');
})->with(['the reviewed commit' => true, 'a commit on top' => false]);

it('calls only the rounds quick whose turn applied the suggested fixes', function (): void {
    $quickRun = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $quickRun->id, 'intent' => ReviewAddressFlow::INTENT_APPLY]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $this->run->id, 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    foreach ([$this->run->id, $quickRun->id, null] as $runId) {
        ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $runId]);
    }

    expect(array_column(ThreadReviewAddressData::for($this->thread, $this->jane, [])['rounds'], 'isQuick'))->toBe([false, true, false]);
});
