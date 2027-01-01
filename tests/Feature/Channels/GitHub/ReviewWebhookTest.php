<?php

use App\Enums\TaskMode;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    linkGitHubPerson();
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 99]);
    config()->set('yak.followup.github_review_triage_enabled', true);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
    Bus::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.github.com/repos/acme/web/collaborators/stranger/permission' => Http::response(['permission' => 'read', 'user' => ['id' => 5]])]);
});

/** @param array<string, mixed> $overrides */
function deliverSubmittedReview(array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => 'submitted',
        'review' => ['id' => 500, 'state' => 'commented', 'body' => 'A few thoughts.', 'user' => ['login' => 'alice', 'id' => TEST_GITHUB_PERSON_ID]],
        'pull_request' => ['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9'],
        'repository' => ['full_name' => 'acme/web'],
        'installation' => ['id' => 99],
    ], $overrides);

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request_review',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]);
}

/** @param array<string, mixed> $attributes */
function taskOfReviewedPullRequest(array $attributes = []): YakTask
{
    return YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'repo' => 'acme/web', 'branch_name' => 'yak/x', ...$attributes]);
}

it('triages a review on a pull request of Yak, on the task that writes the code', function (): void {
    $task = taskOfReviewedPullRequest();
    taskOfReviewedPullRequest(['mode' => TaskMode::Review, 'created_at' => now()->subMinute()]);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    ThreadRepository::factory()->create(['repo' => 'acme/web', 'pull_request_number' => 9, 'pull_request_url' => 'https://github.com/acme/web/pull/9']);

    deliverSubmittedReview()->assertOk()->assertJsonPath('ok', true);

    Bus::assertDispatched(TriageReviewJob::class, fn (TriageReviewJob $job) => $job->taskId === $task->id
        && $job->reviewId === 500
        && $job->prNumber === 9
        && $job->reviewState === 'commented'
        && $job->reviewBody === 'A few thoughts.'
        && $job->reviewerLogin === 'alice');
    Bus::assertDispatched(SyncPullRequestReviewThreadsJob::class, fn (SyncPullRequestReviewThreadsJob $job) => $job->repoFullName === 'acme/web' && $job->prNumber === 9);
});

it('triages an approval that has a body', function (): void {
    taskOfReviewedPullRequest();

    deliverSubmittedReview(['review' => ['state' => 'approved', 'body' => 'One nit inline.']])->assertOk();

    Bus::assertDispatched(TriageReviewJob::class);
});

it('starts nothing for a review', function (array $overrides, array $task, string $reason): void {
    taskOfReviewedPullRequest($task);

    deliverSubmittedReview($overrides)->assertOk()->assertWebhookJsonPath('skipped', $reason);

    Bus::assertNotDispatched(TriageReviewJob::class);
    Bus::assertNotDispatched(HandlePullRequestSummonJob::class);
})->with([
    'dismissed' => [['action' => 'dismissed'], [], 'not a submitted review'],
    'by Yak' => [['review' => ['user' => ['login' => 'yak-bot[bot]']]], [], 'yak authored review'],
    'by another bot' => [['review' => ['user' => ['login' => 'some-other-bot[bot]', 'type' => 'Bot']]], [], 'yak authored review'],
    'by the bot login without suffix' => [['review' => ['user' => ['login' => 'yak-bot']]], [], 'yak authored review'],
    'by somebody without write access' => [['review' => ['user' => ['login' => 'stranger', 'id' => 5]]], [], 'reviewer is not allowed to start yak'],
    'on a closed pull request' => [[], ['pr_closed_at' => '2026-01-01 00:00:00'], 'pr not open'],
    'approval without text' => [['review' => ['state' => 'approved', 'body' => '  ']], [], 'empty approval'],
]);

it('ignores reviews when triage is off', function (): void {
    config()->set('yak.followup.github_review_triage_enabled', false);
    taskOfReviewedPullRequest();

    deliverSubmittedReview()->assertOk()->assertWebhookJsonPath('skipped', 'review triage disabled');

    Bus::assertNotDispatched(TriageReviewJob::class);
});

it('summons Yak instead of triage when no task of Yak wrote the pull request', function (?TaskMode $mode): void {
    if ($mode !== null) {
        taskOfReviewedPullRequest(['mode' => $mode]);
    }

    deliverSubmittedReview()->assertOk()->assertWebhookJsonPath('summon', true);

    Bus::assertNotDispatched(TriageReviewJob::class);
    Bus::assertDispatched(HandlePullRequestSummonJob::class);
})->with(['no task' => [null], 'only a review task' => [TaskMode::Review]]);
