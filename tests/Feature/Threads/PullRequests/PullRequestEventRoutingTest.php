<?php

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\SettleCiFailureJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    config()->set('yak.followup.github_review_triage_enabled', true);
    config()->set('yak.followup.github_prefixes', '/yak');
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);

    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api', 'ci_system' => 'github_actions']);
    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->awaitingCi()->create(['thread_id' => $this->thread->id, 'repo' => 'acme-api', 'branch_name' => 'yak/x', 'pr_url' => 'https://github.com/acme/api/pull/188']);
    $this->api = ThreadRepository::factory()->for($this->thread)->withPullRequest(188)->create(['repo' => 'acme-api', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/api/pull/188']);
});

/** The second repository of the thread, with pull request 188 of its own. */
function siblingWebRow(): ThreadRepository
{
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web', 'ci_system' => 'github_actions']);

    return ThreadRepository::factory()->for(test()->thread)->changes()->withPullRequest(188)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'sandbox_path' => '/workspace/web', 'pull_request_url' => 'https://github.com/acme/web/pull/188']);
}

function deliverRoutedGitHubEvent(string $event, array $payload): TestResponse
{
    return test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => $event,
    ])->assertOk();
}

function checkSuiteEvent(string $repo, string $conclusion = 'failure', ?int $suite = null, int $number = 188, array $overrides = []): TestResponse
{
    return deliverRoutedGitHubEvent('check_suite', [
        'action' => 'completed',
        'check_suite' => $overrides + array_filter(['id' => $suite]) + ['head_branch' => 'yak/x', 'conclusion' => $conclusion, 'head_sha' => 'abc', 'head_repository' => ['full_name' => $repo], 'pull_requests' => [['number' => $number]]],
        'repository' => ['full_name' => $repo],
    ]);
}

function settleQueuedCiFailures(): void
{
    Queue::pushed(SettleCiFailureJob::class)->each(fn ($job) => app()->call([$job, 'handle']));
}

/** @param list<array<string, mixed>>|Throwable $runs */
function listedSuiteRuns(array|Throwable $runs): void
{
    $call = test()->partialMock(AppService::class)->shouldReceive('latestCommitWorkflowRunsForBranch');
    $runs instanceof Throwable ? $call->andThrow($runs) : $call->andReturn(array_map(fn (array $run): array => ['id' => 1, 'workflow_id' => $run['check_suite_id'], 'head_sha' => 'abc', 'conclusion' => null, ...$run], $runs));
}

/** Runs the webhook jobs in the queue, and gives the ones that they queued. @param list<ProcessWebhookJob> $jobs */
function runQueuedWebhookJobs(?array $jobs = null): array
{
    $jobs ??= Queue::pushed(ProcessWebhookJob::class)->all();
    Queue::fake();
    array_walk($jobs, fn (ProcessWebhookJob $job) => $job->handle());

    return Queue::pushed(ProcessWebhookJob::class)->all();
}

it('retries only the sibling repository when its CI fails', function () {
    $web = siblingWebRow();

    checkSuiteEvent('acme/web')->assertWebhookJson(['dispatched' => true]);
    settleQueuedCiFailures();

    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $web->id);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($this->api->refresh()->ci_retry_count)->toBe(0);
});

it('does not retry a sibling repository for a check suite of a fork that reuses the branch name', function () {
    siblingWebRow()->forceFill(['last_pushed_sha' => 'pushed'])->save();

    checkSuiteEvent('acme/web', overrides: ['pull_requests' => [], 'head_sha' => 'forked', 'head_repository' => ['full_name' => 'evil/web']])
        ->assertWebhookJson(['skipped' => 'commit is not the head of the branch on the repository']);
    settleQueuedCiFailures();

    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('keeps CI of the primary pull request on the task while it waits', function () {
    $this->api->update(['last_pushed_sha' => 'abc']);

    checkSuiteEvent('acme/api');
    settleQueuedCiFailures();

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->task->is($this->task) && $job->passed === false);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('drops a check result for a commit that is not the branch head', function () {
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    checkSuiteEvent('acme/api')->assertWebhookJson(['skipped' => 'commit is not the head of the branch on the repository']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('records the result on the repository row once no run waits on it', function () {
    $this->task->update(['status' => TaskStatus::Success]);

    checkSuiteEvent('acme/api')->assertWebhookJson(['dispatched' => true]);
    settleQueuedCiFailures();

    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $this->api->id);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($this->api->refresh()->ci_status)->toBe('failing');

    listedSuiteRuns([]);
    checkSuiteEvent('acme/api', 'success');

    expect($this->api->refresh()->ci_status)->toBe('passing');
});

it('waits for the other workflows of a commit before it counts as passed', function (string $before, string $after) {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => $before])->save();

    listedSuiteRuns([['check_suite_id' => 71, 'status' => 'completed'], ['check_suite_id' => 72, 'status' => 'in_progress']]);
    checkSuiteEvent('acme/api', 'success', 71)->assertWebhookJson(['skipped' => 'other workflows of the commit still run']);
    expect($this->api->refresh()->ci_status)->toBe($after);

    // GitHub can still list the workflow that just reported as running.
    listedSuiteRuns([['check_suite_id' => 71, 'status' => 'in_progress'], ['check_suite_id' => 72, 'status' => 'completed']]);
    checkSuiteEvent('acme/api', 'success', 71)->assertWebhookJson(['dispatched' => true]);
    expect($this->api->refresh()->ci_status)->toBe('passing');
})->with([['running', 'running'], ['passing', 'running'], ['failing', 'failing']]);

it('looks again at the passes of two workflows that ended together', function (string $conclusion, bool $passes) {
    $this->api->update(['last_pushed_sha' => 'abc']);
    listedSuiteRuns([['check_suite_id' => 71, 'status' => 'in_progress'], ['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    checkSuiteEvent('acme/api', 'success', 71);
    checkSuiteEvent('acme/api', 'success', 72);

    $secondLooks = runQueuedWebhookJobs();

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($secondLooks)->toHaveCount(2)->and($secondLooks[0]->delay)->toBe(60);

    listedSuiteRuns([['check_suite_id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => $conclusion]]);

    expect(runQueuedWebhookJobs($secondLooks))->toBe([]);
    Queue::assertPushed(ProcessCIResultJob::class, $passes ? 1 : 0);
})->with(['both passed' => ['success', true], 'the other failed in the meantime' => ['failure', false], 'somebody cancelled the other' => ['cancelled', false]]);

it('asks again later when GitHub does not say, and starts no second fix of a failure', function (?string $before, bool $passes) {
    $web = siblingWebRow();
    $web->forceFill(['last_pushed_sha' => 'abc', 'last_commit_sha' => 'abc', 'ci_status' => $before, 'ci_retry_count' => 1])->save();
    listedSuiteRuns(new RuntimeException('GitHub is down'));
    Queue::fake();
    checkSuiteEvent('acme/web', 'success');

    $looks = runQueuedWebhookJobs(runQueuedWebhookJobs());

    expect($looks)->toHaveCount(1)->and($looks[0]->delay)->toBe(300)
        ->and($web->refresh()->ci_status)->toBe($before);

    listedSuiteRuns([['check_suite_id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => $passes ? 'success' : 'failure']]);
    $this->travel(31)->minutes();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect(runQueuedWebhookJobs($looks))->toBe([])->and($web->refresh()->ci_status)->toBe($passes ? 'passing' : $before)
        ->and($web->ci_retry_count)->toBe($passes ? 0 : 1);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
})->with([
    'a failure that was solved' => ['failing', true],
    'a failure that is still there' => ['failing', false],
    'no answer yet' => [null, true],
]);

it('does not pass a held commit after a push that Yak did not hear of yet', function (array $runsOfNewCommit) {
    $web = siblingWebRow();
    $web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'running', 'pull_request_url' => null, 'pull_request_number' => null])->save();
    listedSuiteRuns([['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    checkSuiteEvent('acme/web', 'success');
    $secondLooks = runQueuedWebhookJobs();

    listedSuiteRuns($runsOfNewCommit);
    runQueuedWebhookJobs($secondLooks);

    expect($secondLooks)->toHaveCount(1)->and($web->refresh()->ci_status)->toBe('running');
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
})->with([
    'its workflows run' => [[['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'in_progress']]],
    'its workflows passed' => [[['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'completed', 'conclusion' => 'success']]],
    'its workflows are not listed yet' => [[]],
]);

it('looks only once more at a held pass, because the workflow that still runs reports itself', function () {
    siblingWebRow();
    listedSuiteRuns([['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    checkSuiteEvent('acme/web', 'success');

    expect(runQueuedWebhookJobs(runQueuedWebhookJobs()))->toBe([]);
});

it('does not pass a commit at once when GitHub lists the runs of a newer one', function () {
    $web = siblingWebRow();
    $web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'running'])->save();
    listedSuiteRuns([['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'in_progress']]);

    checkSuiteEvent('acme/web', 'success');

    expect($web->refresh()->ci_status)->toBe('running');
});

it('stops asking when GitHub never says', function () {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'failing'])->save();
    listedSuiteRuns(new RuntimeException('GitHub is down'));
    Queue::fake();
    checkSuiteEvent('acme/api', 'success');

    for ($jobs = Queue::pushed(ProcessWebhookJob::class)->all(), $runs = 0; $jobs !== []; $runs++) {
        $jobs = runQueuedWebhookJobs($jobs);
    }

    expect($runs)->toBe(6);
});

it('opens the pull request of a repository once when two passes come together', function () {
    siblingWebRow()->forceFill(['last_pushed_sha' => 'abc', 'pull_request_url' => null, 'pull_request_number' => null])->save();
    listedSuiteRuns([]);

    checkSuiteEvent('acme/web', 'success', 71)->assertWebhookJson(['dispatched' => true]);
    checkSuiteEvent('acme/web', 'success', 72)->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, 1);
});

it('does not take checks that run again for a new commit', function (?int $startedMinutesAgo) {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['last_pushed_sha' => 'abc', 'last_commit_sha' => 'abc', 'ci_status' => 'passing'])->save();
    $this->api->forceFill(['ci_started_at' => $startedMinutesAgo === null ? null : now()->subMinutes($startedMinutesAgo)])->save();
    listedSuiteRuns([['check_suite_id' => 72, 'status' => 'in_progress']]);

    checkSuiteEvent('acme/api', 'success');

    expect($this->api->refresh())->ci_status->toBe('running')->ci_finished_at->toBeNull()
        ->and($this->api->receivedCommitSince('abc', now()->subMinutes(5)))->toBeFalse();
})->with(['checks with a start' => 60, 'checks of a linked pull request' => null]);

it('does not pass a task while another workflow runs or GitHub cannot say', function (array|Throwable $runs) {
    $this->api->update(['last_pushed_sha' => 'abc']);
    listedSuiteRuns($runs);

    checkSuiteEvent('acme/api', 'success')->assertWebhookJson(['skipped' => 'other workflows of the commit still run']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'another workflow runs' => [[['check_suite_id' => 72, 'status' => 'queued']]],
    'GitHub does not answer' => [new RuntimeException('GitHub is down')],
]);

it('acts on a failed workflow while the others still run', function () {
    $this->api->update(['last_pushed_sha' => 'abc']);
    listedSuiteRuns([['check_suite_id' => 72, 'status' => 'in_progress']]);

    checkSuiteEvent('acme/api')->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->passed === false);
});

it('counts a last workflow that was skipped or neutral as passed', function (string $conclusion) {
    $web = siblingWebRow();
    $this->api->update(['last_pushed_sha' => 'abc']);
    listedSuiteRuns([['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => 'success']]);

    checkSuiteEvent('acme/api', $conclusion)->assertWebhookJson(['dispatched' => true]);
    checkSuiteEvent('acme/web', $conclusion)->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->passed === true);
    expect($web->refresh()->ci_status)->toBe('passing');
})->with(['skipped', 'neutral']);

it('keeps the failure of another workflow when the last one was skipped', function (array $runs, ?string $skipped) {
    $web = siblingWebRow();
    $web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'failing'])->save();
    listedSuiteRuns($runs);

    checkSuiteEvent('acme/web', 'skipped')->assertWebhookJson($skipped === null ? ['dispatched' => true] : ['skipped' => $skipped]);

    expect($web->refresh()->ci_status)->toBe($skipped === null ? 'passing' : 'failing');
})->with(function () {
    $run = fn (int $id, int $workflow, string $conclusion): array => ['id' => $id, 'workflow_id' => $workflow, 'check_suite_id' => 60 + $id, 'status' => 'completed', 'conclusion' => $conclusion];
    $failed = 'another workflow of the commit failed';

    return [
        'failure' => [[$run(12, 5, 'failure')], $failed],
        'cancelled' => [[$run(12, 5, 'cancelled')], $failed],
        'action required' => [[$run(12, 5, 'action_required')], $failed],
        'cancelled by a newer run of the same workflow' => [[$run(11, 5, 'cancelled'), $run(12, 5, 'success')], null],
        'a newer run of another workflow' => [[$run(11, 5, 'cancelled'), $run(12, 6, 'success')], $failed],
    ];
});

it('records the checks of a person\'s branch only when a thread has its pull request', function () {
    $this->task->update(['status' => TaskStatus::Success]);
    $branch = ['head_branch' => 'fix/sign-up'];
    listedSuiteRuns([]);

    checkSuiteEvent('acme/api', 'success', overrides: $branch)->assertWebhookJson(['skipped' => 'not a yak branch']);

    $this->api->forceFill(['branch' => 'fix/sign-up'])->save();
    YakTask::factory()->create(['repo' => $this->api->repo, 'branch_name' => 'fix/sign-up', 'status' => TaskStatus::Running, 'answer_only' => false]);
    checkSuiteEvent('acme/api', 'success', overrides: $branch)->assertWebhookJson(['dispatched' => true]);

    expect($this->api->refresh()->ci_status)->toBe('passing');
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

function siblingComment(string $repo, string $body, string $type = 'User', int $number = 188): TestResponse
{
    return deliverRoutedGitHubEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => $number, 'pull_request' => ['html_url' => "https://github.com/{$repo}/pull/{$number}"]],
        'comment' => ['id' => 5, 'body' => $body, 'user' => ['login' => 'sam', 'type' => $type]],
        'repository' => ['full_name' => $repo],
    ]);
}

function siblingReview(string $repo, string $state, string $body, int $number = 188): TestResponse
{
    return deliverRoutedGitHubEvent('pull_request_review', [
        'action' => 'submitted',
        'review' => ['id' => 9, 'state' => $state, 'body' => $body, 'user' => ['login' => 'sam', 'type' => 'User']],
        'pull_request' => ['number' => $number, 'html_url' => "https://github.com/{$repo}/pull/{$number}"],
        'repository' => ['full_name' => $repo],
    ]);
}

function permitCommenter(bool $isPermitted = true): void
{
    test()->mock(AllowedPeople::class)->shouldReceive('permits')->andReturn($isPermitted);
}

it('starts a turn for a sibling comment and a review with feedback, naming the repository and the commenter', function () {
    $web = siblingWebRow();
    permitCommenter();

    siblingComment('acme/web', '/yak rename the field')->assertWebhookJson(['dispatched' => true]);
    siblingReview('acme/web', 'changes_requested', '/yak Please add a test');

    $jobs = Queue::pushed(StartRepositoryTurnJob::class);
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]->threadRepositoryId)->toBe($web->id)->and($jobs[0]->commenterLogin)->toBe('sam')
        ->and($jobs[0]->prompt)->toContain('acme/web#188')->toContain('rename the field')
        ->and($jobs[1]->prompt)->toContain('acme/web#188')->toContain('Please add a test');
});

it('starts no sibling turn for a person who may not steer Yak', function () {
    siblingWebRow();
    permitCommenter(false);

    siblingComment('acme/web', '/yak rename the field');
    siblingReview('acme/web', 'changes_requested', '/yak Please add a test');

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('ignores sibling feedback without the prefix or from a bot', function () {
    siblingWebRow();
    permitCommenter();

    foreach ([['approved', 'LGTM'], ['commented', 'nice'], ['changes_requested', 'Please add a test'], ['changes_requested', '']] as [$state, $body]) {
        siblingReview('acme/web', $state, $body);
    }
    siblingComment('acme/web', '/yak do it', 'Bot');
    siblingComment('acme/web', 'looks good');

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('ignores sibling reviews when review triage is disabled', function () {
    siblingWebRow();
    permitCommenter();
    config()->set('yak.followup.github_review_triage_enabled', false);

    siblingReview('acme/web', 'commented', '/yak do it');

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('declines a comment on a merged sibling pull request', function () {
    permitCommenter();
    config()->set('yak.channels.github.installation_id', 1);
    siblingWebRow()->forceFill(['pull_request_state' => 'merged'])->save();
    $service = Mockery::mock(AppService::class)->makePartial();
    $service->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $service->shouldReceive('addReaction')->once();
    $service->shouldReceive('commentOnPullRequest')->once()->withArgs(fn ($installation, $repo, $number, $text) => $repo === 'acme/web' && $number === 188 && str_contains($text, 'already merged'));
    app()->instance(AppService::class, $service);

    siblingComment('acme/web', '/yak more')->assertWebhookJson(['skipped' => 'pr not open']);

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('updates only the row of the pull request that closed', function () {
    $web = siblingWebRow();

    deliverRoutedGitHubEvent('pull_request', [
        'action' => 'closed',
        'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/188', 'merged' => true, 'number' => 188],
        'repository' => ['full_name' => 'acme/web'],
    ]);

    expect($web->refresh()->pull_request_state)->toBe('merged')->and($this->api->refresh()->pull_request_state)->toBe('open');
});

it('ignores events on a context repository', function () {
    Repository::factory()->create(['slug' => 'acme-docs', 'github_full_name' => 'acme/docs']);
    ThreadRepository::factory()->for($this->thread)->context()->create(['repo' => 'acme-docs', 'branch' => 'yak/x', 'pull_request_number' => 3, 'pull_request_url' => 'https://github.com/acme/docs/pull/3']);

    checkSuiteEvent('acme/docs', 'failure', number: 3)->assertWebhookJson(['skipped' => 'context repo']);
    siblingComment('acme/docs', '/yak hi', number: 3)->assertWebhookJson(['skipped' => 'context repo']);

    Queue::assertNothingPushed();
});

it('starts feedback turns on the thread that took up a pull request it did not open', function () {
    permitCommenter();
    $owner = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $owner->id, 'repo' => 'acme-api', 'branch_name' => 'yak/thread', 'pr_url' => null]);
    $row = ThreadRepository::factory()->for($owner)->withPullRequest(300)->create(['repo' => 'acme-api', 'branch' => 'fix/sign-up', 'pull_request_url' => 'https://github.com/acme/api/pull/300']);
    YakTask::factory()->create(['repo' => 'acme-api', 'pr_url' => 'https://github.com/acme/api/pull/300', 'targets_external_pr' => true]);

    siblingComment('acme/api', '/yak rename the field', number: 300)->assertWebhookJson(['dispatched' => true]);
    siblingReview('acme/api', 'commented', '/yak Please add a test', 300);

    expect(Queue::pushed(StartRepositoryTurnJob::class)->pluck('threadRepositoryId')->all())->toBe([$row->id, $row->id]);
    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
});
