<?php

use App\Channels\GitHub\ResentDeliveries;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\BranchDeployment;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const RESEND_COMMAND = 'yak:resend-failed-github-webhooks';

beforeEach(function (): void {
    config()->set('yak.channels.github', [
        'driver' => 'github', 'webhook_secret' => 'secret', 'installation_id' => 42,
        'app_bot_login' => 'yak-bot[bot]', 'app_bot_login_override' => 'yak-bot[bot]',
    ]);
    linkGitHubPerson();
    useGitHubAppKey();
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class]);
});

function failedDelivery(int $id, string $guid, array $overrides = []): array
{
    return [...[
        'id' => $id, 'guid' => $guid, 'delivered_at' => now()->toIso8601String(), 'redelivery' => false,
        'status' => '502 ', 'status_code' => 502, 'event' => 'pull_request', 'action' => 'opened', 'repository_id' => 7,
    ], ...$overrides];
}

/** Turns the command on, then moves past the moment it started to count from. */
function startResending(): void
{
    test()->failed = [];
    Http::fake([
        'api.github.com/app/hook/deliveries/*/attempts' => fn (Request $request) => answerResend($request),
        'api.github.com/app/hook/deliveries?*' => fn () => Http::response(test()->failed),
    ]);
    test()->artisan(RESEND_COMMAND)->assertSuccessful();
    test()->travel(1)->minutes();
}

/** Answers like GitHub, which accepts only an object as the body. */
function answerResend(Request $request): PromiseInterface
{
    return $request->body() === '{}' ? Http::response([], 202) : Http::response(['message' => "Invalid request.\n\n[] is not an object or null."], 422);
}

/** @return list<string> the ids of the deliveries GitHub was asked to send again, in order */
function resentIds(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST')
        ->map(fn (array $pair): string => explode('/', $pair[0]->url())[6])->values()->all();
}

function postDelivery(string $event, array $payload, string $guid = 'g1'): TestResponse
{
    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => $event, 'X-GitHub-Delivery' => $guid,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]);
}

function latePullRequest(string $action, array $overrides = []): array
{
    return [
        'action' => $action,
        'repository' => ['full_name' => 'acme/app'],
        'pull_request' => [...[
            'number' => 5, 'html_url' => 'https://github.com/acme/app/pull/5', 'state' => 'open', 'draft' => false, 'title' => 'Add search', 'body' => '',
            'user' => ['login' => 'sam', 'id' => TEST_GITHUB_PERSON_ID], 'requested_reviewers' => [],
            'head' => ['ref' => 'feat/search', 'sha' => 'old', 'repo' => ['full_name' => 'acme/app']],
            'base' => ['ref' => 'main', 'sha' => 'base'],
        ], ...$overrides],
    ];
}

function lateRepository(): Repository
{
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
    app(ResentDeliveries::class)->recordRequest('g1');

    return Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app', 'is_active' => true, 'pr_review_enabled' => true, 'deployments_enabled' => true, 'current_template_version' => 1]);
}

it('asks GitHub for each failed delivery once, oldest first, and leaves out timeouts, rejections and old failures', function (): void {
    startResending();
    $this->failed = [
        failedDelivery(5, 'newer'),
        failedDelivery(4, 'timeout', ['status_code' => 500, 'status' => 'context deadline exceeded (Client.Timeout exceeded while awaiting headers)']),
        failedDelivery(3, 'rejected', ['status_code' => 401, 'status' => '401 ']),
        failedDelivery(2, 'older'),
        failedDelivery(1, 'before-the-start', ['delivered_at' => now()->subHour()->toIso8601String()]),
    ];

    // The fake refuses a body that is not an object, so the count proves what was sent.
    $this->artisan(RESEND_COMMAND)->expectsOutputToContain('Asked GitHub for 2 failed deliveries again')->assertSuccessful();
    $this->artisan(RESEND_COMMAND)->assertSuccessful();

    expect(resentIds())->toBe(['2', '5']);
});

it('reads every page of the list', function (): void {
    Http::fake([
        'api.github.com/app/hook/deliveries/*/attempts' => fn (Request $request) => answerResend($request),
        'api.github.com/app/hook/deliveries?*' => fn (Request $request) => str_contains($request->url(), 'cursor=v1_p9')
            ? Http::response([failedDelivery(1, 'a')])
            : Http::response([failedDelivery(2, 'b')], headers: ['Link' => '<https://api.github.com/app/hook/deliveries?per_page=100&cursor=v1_p9>; rel="next"']),
    ]);

    $this->artisan(RESEND_COMMAND)->assertSuccessful();

    expect(resentIds())->toBe(['1', '2']);
});

it('asks three times with growing waits, then logs the event it lost, and stops for one that arrived', function (): void {
    startResending();
    $this->failed = [failedDelivery(2, 'lost'), failedDelivery(1, 'g1')];
    Log::spy();

    // Minutes since the run before. The waits are 5, 30 and 30 minutes.
    foreach ([0, 4, 2] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan(RESEND_COMMAND)->assertSuccessful();
    }
    expect(resentIds())->toBe(['1', '2', '1', '2']);

    postDelivery('ping', ['zen' => 'ok'])->assertOk();
    foreach ([29, 2, 31, 31] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan(RESEND_COMMAND)->assertSuccessful();
    }

    expect(resentIds())->toBe(['1', '2', '1', '2', '2']);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['count'] === 1 && $context['deliveries'][0]['guid'] === 'lost' && $context['deliveries'][0]['event'] === 'pull_request');
});

it('does nothing without a GitHub App', function (): void {
    config()->set('yak.channels.github.app_id', null);

    $this->artisan(RESEND_COMMAND)->assertSuccessful();

    Http::assertNothingSent();
});

it('handles a late opened event with the commit the pull request has now', function (): void {
    lateRepository();
    Http::fake(['api.github.com/repos/acme/app/pulls/5' => Http::response(latePullRequest('opened', ['head' => ['ref' => 'feat/search', 'sha' => 'new', 'repo' => ['full_name' => 'acme/app']]])['pull_request']), '*' => Http::response([])]);

    postDelivery('pull_request', latePullRequest('opened'))->assertOk();

    expect(BranchDeployment::sole()->current_commit_sha)->toBe('new')
        ->and(json_decode((string) YakTask::sole()->context, true)['head_sha'])->toBe('new');
    Queue::assertPushed(DeployBranchJob::class);
});

it('drops a late event whose state no longer holds', function (string $action, string $stateNow): void {
    lateRepository();
    $row = ThreadRepository::factory()->for(Thread::factory())->withPullRequest(5)->create(['repo' => 'acme-app', 'pull_request_head_sha' => 'current']);
    Http::fake(['api.github.com/repos/acme/app/pulls/5' => Http::response(latePullRequest($action, ['state' => $stateNow])['pull_request'])]);

    postDelivery('pull_request', latePullRequest($action))->assertOk();

    expect($row->refresh()->pull_request_head_sha)->toBe('current')->and($row->pull_request_state)->toBe('open')->and(YakTask::count())->toBe(0);
    Queue::assertNotPushed(DeployBranchJob::class);
})->with([['opened', 'closed'], ['closed', 'open']]);

it('keeps the approval of a commit that Yak already reviewed', function (): void {
    lateRepository();
    $row = ThreadRepository::factory()->for(Thread::factory())->withPullRequest(5)->create(['repo' => 'acme-app', 'pull_request_head_sha' => 'before']);
    PrReview::factory()->create(['pr_url' => 'https://github.com/acme/app/pull/5', 'commit_sha_reviewed' => 'old', 'dismissed_at' => null]);
    Http::fake(['api.github.com/repos/acme/app/pulls/5' => Http::response(latePullRequest('synchronize')['pull_request'])]);

    postDelivery('pull_request', latePullRequest('synchronize'))->assertOk();

    expect($row->refresh()->pull_request_head_sha)->toBe('old');
    Queue::assertNotPushed(WithdrawApprovalsOnPushJob::class);
});

it('refreshes a preview to the newest commit of the branch on a late push', function (): void {
    $deployment = BranchDeployment::factory()->create(['repository_id' => lateRepository()->id, 'branch_name' => 'feat/search', 'status' => 'running']);
    Http::fake(['api.github.com/repos/acme/app/branches/*' => Http::response(['commit' => ['sha' => 'new']])]);

    postDelivery('push', ['ref' => 'refs/heads/feat/search', 'after' => 'old', 'repository' => ['full_name' => 'acme/app']])->assertOk();

    Queue::assertPushed(UpdateDeploymentJob::class, fn (UpdateDeploymentJob $job): bool => $job->deploymentId === $deployment->id && $job->commitSha === 'new');
});

it('keeps the preview of a branch that exists again on a late delete', function (): void {
    BranchDeployment::factory()->create(['repository_id' => lateRepository()->id, 'branch_name' => 'feat/search', 'status' => 'running']);
    Http::fake(['api.github.com/repos/acme/app/branches/*' => Http::response(['commit' => ['sha' => 'new']])]);

    postDelivery('delete', ['ref' => 'feat/search', 'ref_type' => 'branch', 'repository' => ['full_name' => 'acme/app']])->assertOk();

    Queue::assertNothingPushed();
});

it('keeps the newest verdict of a reviewer when an older review arrives late', function (): void {
    lateRepository();
    $row = ThreadRepository::factory()->for(Thread::factory())->withPullRequest(5)->create(['repo' => 'acme-app', 'pull_request_reviews' => ['sam' => ['state' => 'approved', 'commitSha' => 'new']]]);
    $review = fn (int $id, string $state, string $sha): array => ['id' => $id, 'state' => $state, 'body' => '', 'commit_id' => $sha, 'user' => ['login' => 'Sam', 'type' => 'User']];
    Http::fake(['api.github.com/repos/acme/app/pulls/5/reviews*' => Http::response([$review(1, 'CHANGES_REQUESTED', 'old'), $review(2, 'APPROVED', 'new')]), '*' => Http::response([])]);

    postDelivery('pull_request_review', ['action' => 'submitted', 'review' => $review(1, 'changes_requested', 'old'), 'pull_request' => ['number' => 5, 'html_url' => 'https://github.com/acme/app/pull/5'], 'repository' => ['full_name' => 'acme/app']])->assertOk();

    expect($row->refresh()->pull_request_reviews['sam'])->toBe(['state' => 'approved', 'commitSha' => 'new']);
});

it('queues only a delivery that Yak asked for again as a late event, safe to retry and in order', function (): void {
    lateRepository();
    Queue::fake();
    $review = ['action' => 'submitted', 'review' => ['id' => 1, 'state' => 'approved'], 'pull_request' => ['number' => 5], 'repository' => ['full_name' => 'acme/app']];
    $isLate = fn (ProcessWebhookJob $job): bool => $job->method === 'runLateEvent';

    postDelivery('pull_request_review', $review, guid: 'first-try')->assertOk();
    Queue::assertNotPushed(ProcessWebhookJob::class, $isLate);

    postDelivery('pull_request_review', $review)->assertOk();
    Queue::assertPushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $isLate($job) && $job->lockKey === 'github-pr:acme/app:5' && $job->maxExceptions === 3);
});
