<?php

use App\Enums\TaskMode;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/CommentWebhookHelpers.php';

beforeEach(function (): void {
    linkGitHubPerson();
    useCommentWebhooks();
    config()->set('yak.followup.github_review_triage_enabled', true);
    Queue::fake()->except(ProcessWebhookJob::class);
});

it('sends a review to the summon job unless Yak owns the pull request', function (?array $task, string $job) {
    if ($task !== null) {
        YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/web/pull/9', ...$task]);
    }

    postCommentDelivery('pull_request_review', submittedReviewEvent('A few thoughts.'))->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class, $job === HandlePullRequestSummonJob::class ? 1 : 0);
    Queue::assertPushed(TriageReviewJob::class, $job === TriageReviewJob::class ? 1 : 0);
    Queue::assertPushed($job, fn (object $pushed): bool => $pushed->reviewId === 500 && $pushed->prNumber === 9);
    Http::assertNothingSent();
})->with([
    'no task' => [null, HandlePullRequestSummonJob::class],
    'an earlier summon' => [['mode' => TaskMode::Fix, 'targets_external_pr' => true], HandlePullRequestSummonJob::class],
    'work of Yak' => [['mode' => TaskMode::Fix], TriageReviewJob::class],
]);

it('sends a prefixed comment on a pull request of a person to the summon job', function (bool $hasReviewTask) {
    if ($hasReviewTask) {
        YakTask::factory()->success()->create(['mode' => TaskMode::Review, 'pr_url' => 'https://github.com/acme/web/pull/9']);
    }

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak add a test'))->assertOk()->assertWebhookJsonPath('summon', true);

    Queue::assertPushed(HandlePullRequestSummonJob::class, fn (HandlePullRequestSummonJob $job): bool => $job->repoFullName === 'acme/web'
        && $job->prNumber === 9
        && $job->summonerLogin === 'alex'
        && $job->issueCommentId === 42
        && $job->issueCommentBody === '/yak add a test');
    Queue::assertNotPushed(FlushFollowUpBatchJob::class);
    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Http::assertNothingSent();
})->with(['Yak never worked on it' => false, 'Yak only reviewed it' => true]);

it('leaves the rest of a pull request of a person alone', function (string $event, array $payload, string $reason) {
    postCommentDelivery($event, $payload)->assertOk()->assertWebhookJsonPath('skipped', $reason);

    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    Http::assertNothingSent();
})->with(fn (): array => [
    'a comment without the prefix' => ['issue_comment', pullRequestCommentEvent('looks good'), 'no yak prefix'],
    // The id of a linked person, so only the bot guard stops them.
    'a comment of a bot' => ['issue_comment', pullRequestCommentEvent('/yak do it', commentAuthor('other[bot]', type: 'Bot')), 'yak authored comment'],
    'a review of a bot' => ['pull_request_review', submittedReviewEvent('/yak do it', commentAuthor('other[bot]', type: 'Bot')), 'yak authored review'],
]);
