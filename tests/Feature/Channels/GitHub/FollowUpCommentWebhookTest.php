<?php

use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\FollowUpPendingComment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/CommentWebhookHelpers.php';

const FOLLOW_UP_PR_URL = 'https://github.com/acme/web/pull/9';

beforeEach(function (): void {
    linkGitHubPerson();
    useCommentWebhooks();
    config()->set('yak.followup.github_batch_window_seconds', 60);
    config()->set('yak.followup.github_review_triage_enabled', false);
    Queue::fake()->except(ProcessWebhookJob::class);
});

function followUpTask(string $state = 'success'): YakTask
{
    return YakTask::factory()->{$state}()->create(['pr_url' => FOLLOW_UP_PR_URL, 'pr_number' => 9, 'repo' => 'acme/web', 'branch_name' => 'yak/x']);
}

it('buffers prefixed comments and queues one batch for them', function () {
    $this->freezeSecond();
    $task = followUpTask();
    Http::fake(['api.github.com/repos/acme/web/issues/comments/42/reactions' => Http::response(['id' => 1], 201)]);

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak please add tests'))->assertOk()->assertJsonPath('ok', true);
    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak one more thing'))->assertOk();

    $comments = FollowUpPendingComment::query()->orderBy('id')->get();
    expect($comments->pluck('body')->all())->toBe(['please add tests', 'one more thing'])
        ->and($comments[0]->only(['yak_task_id', 'pr_url', 'author', 'file', 'github_comment_id']))
        ->toBe(['yak_task_id' => $task->id, 'pr_url' => FOLLOW_UP_PR_URL, 'author' => 'alex', 'file' => null, 'github_comment_id' => 42]);
    Queue::assertPushed(FlushFollowUpBatchJob::class, 1);
    Queue::assertPushed(FlushFollowUpBatchJob::class, fn (FlushFollowUpBatchJob $job): bool => $job->prUrl === FOLLOW_UP_PR_URL && now()->addMinute()->equalTo($job->delay));
    Http::assertSent(fn (Request $request): bool => $request['content'] === 'eyes');
});

it('keeps the file, line and diff of a line comment', function (array $comment, int $line) {
    followUpTask();
    Http::fake(['api.github.com/repos/acme/web/pulls/comments/77/reactions' => Http::response(['id' => 1], 201)]);

    postCommentDelivery('pull_request_review_comment', lineCommentEvent('/yak rename this', $comment))->assertOk();

    expect(FollowUpPendingComment::sole()->only(['body', 'file', 'line', 'diff_hunk', 'github_comment_id']))
        ->toBe(['body' => 'rename this', 'file' => 'app/Foo.php', 'line' => $line, 'diff_hunk' => '@@ -1 +1 @@', 'github_comment_id' => 77]);
    Queue::assertPushed(FlushFollowUpBatchJob::class, 1);
})->with([
    'a line' => [[], 42],
    'a line that the diff no longer has' => [['line' => null, 'original_line' => 7], 7],
]);

it('leaves a comment alone', function (string $event, array $payload, ?string $reason) {
    followUpTask();

    $response = postCommentDelivery($event, $payload)->assertOk();

    if ($reason !== null) {
        $response->assertWebhookJsonPath('skipped', $reason);
    }
    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Queue::assertNotPushed(FlushFollowUpBatchJob::class);
    Http::assertNothingSent();
})->with(fn (): array => [
    'no prefix' => ['issue_comment', pullRequestCommentEvent('looks good to me'), 'no yak prefix'],
    // These carry the id of a linked person, so only the bot guard stops them.
    'the app itself' => ['issue_comment', pullRequestCommentEvent('/yak do it', commentAuthor('yak-bot[bot]')), 'yak authored comment'],
    'the app without its suffix' => ['issue_comment', pullRequestCommentEvent('/yak do it', commentAuthor('yak-bot')), 'yak authored comment'],
    'another bot' => ['issue_comment', pullRequestCommentEvent('/yak do it', commentAuthor('other[bot]', type: 'Bot')), 'yak authored comment'],
    'a comment on a plain issue' => ['issue_comment', ['action' => 'created', 'issue' => ['number' => 9], 'comment' => ['id' => 42, 'body' => '/yak do it', 'user' => commentAuthor()], 'repository' => ['full_name' => 'acme/web']], null],
]);

it('leaves line comments to the review when triage is on', function () {
    followUpTask();
    config()->set('yak.followup.github_review_triage_enabled', true);

    postCommentDelivery('pull_request_review_comment', lineCommentEvent('/yak rename this'))->assertOk()->assertWebhookJsonPath('skipped', 'handled by review triage');

    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Queue::assertNotPushed(FlushFollowUpBatchJob::class);
});

it('refuses a comment with a wrong or missing signature', function (string $signature) {
    followUpTask();

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak do it'), $signature)->assertForbidden();

    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    'another secret' => fn (): string => 'sha256=' . hash_hmac('sha256', (string) json_encode(pullRequestCommentEvent('/yak do it')), 'wrong'),
    'none' => '',
]);

it('says on a merged pull request that it cannot push there', function () {
    followUpTask('merged');
    Http::fake([
        'api.github.com/repos/acme/web/issues/comments/42/reactions' => Http::response(['id' => 1], 201),
        'api.github.com/repos/acme/web/issues/9/comments' => Http::response(['id' => 1], 201),
    ]);

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak add more tests'))->assertOk()->assertWebhookJsonPath('skipped', 'pr not open');

    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Queue::assertNotPushed(FlushFollowUpBatchJob::class);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/9/comments') && str_contains($request['body'], 'already merged or closed'));
});

it('treats the pull request of the thread and of a further repository alike', function (string $body, array $user, bool $isClosed, string $reason) {
    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api', 'branch_name' => 'yak/x', 'pr_url' => 'https://github.com/acme/api/pull/9', 'pr_merged_at' => $isClosed ? now() : null]);
    ThreadRepository::factory()->for($thread)->withPullRequest(9)->create(['repo' => 'acme-api', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/api/pull/9']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => FOLLOW_UP_PR_URL, 'pull_request_state' => $isClosed ? 'merged' : 'open']);
    if ($isClosed) {
        Http::fake(['api.github.com/repos/*' => Http::response(['id' => 1], 201)]);
    }

    foreach (['acme/api', 'acme/web'] as $repo) {
        postCommentDelivery('issue_comment', pullRequestCommentEvent($body, $user, $repo))->assertOk()->assertWebhookJson(['skipped' => $reason]);
    }

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
    $this->assertDatabaseCount('follow_up_pending_comments', 0);
})->with(fn (): array => [
    'no prefix' => ['looks good', commentAuthor(), false, 'no yak prefix'],
    'a bot' => ['/yak do it', commentAuthor(type: 'Bot'), false, 'yak authored comment'],
    'a closed pull request' => ['/yak do it', commentAuthor(), true, 'pr not open'],
]);
