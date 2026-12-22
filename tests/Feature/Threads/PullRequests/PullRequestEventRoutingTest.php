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
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
        'installation_id' => 0,
    ]);
    config()->set('yak.followup.github_review_triage_enabled', true);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();

    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api', 'ci_system' => 'github_actions']);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web', 'ci_system' => 'github_actions']);
    Repository::factory()->create(['slug' => 'acme-docs', 'github_full_name' => 'acme/docs', 'ci_system' => 'github_actions']);

    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->awaitingCi()->create(['thread_id' => $this->thread->id, 'repo' => 'acme-api', 'branch_name' => 'yak/x', 'pr_url' => 'https://github.com/acme/api/pull/188']);
    $this->api = ThreadRepository::factory()->for($this->thread)->withPullRequest(188)->create(['repo' => 'acme-api', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/api/pull/188']);
    $this->web = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(188)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'sandbox_path' => '/workspace/web', 'pull_request_url' => 'https://github.com/acme/web/pull/188']);
    $this->docs = ThreadRepository::factory()->for($this->thread)->context()->create(['repo' => 'acme-docs', 'branch' => 'yak/x']);
});

function permitSiblingFeedback(): void
{
    test()->mock(AllowedPeople::class)->shouldReceive('permits')->andReturn(true);
}

function sendGitHub(string $event, array $payload): TestResponse
{
    return test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => $event,
    ]);
}

function checkSuite(string $repo, string $conclusion = 'failure', int $number = 188): array
{
    return [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/x', 'conclusion' => $conclusion, 'head_sha' => 'abc', 'head_repository' => ['full_name' => $repo], 'pull_requests' => [['number' => $number]]],
        'repository' => ['full_name' => $repo],
    ];
}

function issueComment(string $repo, string $body, string $type = 'User', int $number = 188): array
{
    return [
        'action' => 'created',
        'issue' => ['number' => $number, 'pull_request' => ['html_url' => "https://github.com/{$repo}/pull/{$number}"]],
        'comment' => ['id' => 5, 'body' => $body, 'user' => ['login' => 'sam', 'type' => $type]],
        'repository' => ['full_name' => $repo],
    ];
}

it('retries only the sibling repo when its CI fails', function () {
    sendGitHub('check_suite', checkSuite('acme/web'))->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::pushed(SettleCiFailureJob::class)->each(fn ($job) => app()->call([$job, 'handle']));
    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $this->web->id);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($this->api->refresh()->ci_retry_count)->toBe(0);
});

it('does not retry a sibling repo for a fork check suite reusing the branch name', function () {
    $this->web->forceFill(['branch' => 'yak/x', 'last_pushed_sha' => 'pushed'])->save();
    $payload = checkSuite('acme/web');
    $payload['check_suite']['pull_requests'] = [];
    $payload['check_suite']['head_sha'] = 'forked';
    $payload['check_suite']['head_repository'] = ['full_name' => 'evil/web'];

    sendGitHub('check_suite', $payload)->assertOk();

    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('keeps primary pull request CI on the task path', function () {
    $this->api->update(['last_pushed_sha' => 'abc']);

    sendGitHub('check_suite', checkSuite('acme/api'))->assertOk();

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->task->is($this->task));
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('drops a check result for a commit that is not the branch head', function () {
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    sendGitHub('check_suite', checkSuite('acme/api'))->assertOk()->assertWebhookJson(['skipped' => 'commit is not the head of the branch on the repository']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('sends primary pull request CI to the repo row once no run waits on it', function () {
    $this->task->update(['status' => TaskStatus::Success]);

    sendGitHub('check_suite', checkSuite('acme/api'))->assertOk()->assertWebhookJson(['dispatched' => true]);
    Queue::pushed(SettleCiFailureJob::class)->each(fn ($job) => app()->call([$job, 'handle']));

    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $this->api->id);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($this->api->refresh()->ci_status)->toBe('failing');
});

it('records a green primary result on the repo row once no run waits on it', function () {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['ci_status' => 'failing'])->save();
    workflowRunsOfSuites([]);

    sendGitHub('check_suite', checkSuite('acme/api', 'success'))->assertOk();

    expect($this->api->refresh()->ci_status)->toBe('passing');
});

/** @param list<array<string, mixed>>|Throwable $runs */
function workflowRunsOfSuites(array|Throwable $runs): void
{
    $call = test()->partialMock(AppService::class)->shouldReceive('latestCommitWorkflowRunsForBranch');
    $runs instanceof Throwable ? $call->andThrow($runs) : $call->andReturn(array_map(fn (array $run): array => ['id' => 1, 'workflow_id' => $run['check_suite_id'], 'head_sha' => 'abc', 'conclusion' => null, ...$run], $runs));
}

it('waits for the other workflows of a commit before it counts as passed', function (string $before, string $after) {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => $before])->save();
    $payload = checkSuite('acme/api', 'success');
    $payload['check_suite']['id'] = 71;

    workflowRunsOfSuites([['check_suite_id' => 71, 'status' => 'completed'], ['check_suite_id' => 72, 'status' => 'in_progress']]);
    sendGitHub('check_suite', $payload)->assertOk()->assertWebhookJson(['skipped' => 'other workflows of the commit still run']);
    expect($this->api->refresh()->ci_status)->toBe($after);

    // GitHub can still list the workflow that just reported as running.
    workflowRunsOfSuites([['check_suite_id' => 71, 'status' => 'in_progress'], ['check_suite_id' => 72, 'status' => 'completed']]);
    sendGitHub('check_suite', $payload)->assertOk()->assertWebhookJson(['dispatched' => true]);
    expect($this->api->refresh()->ci_status)->toBe('passing');
})->with([['running', 'running'], ['passing', 'running'], ['failing', 'failing']]);

/** Runs the webhook jobs in the queue, and gives the ones that they queued. @param list<ProcessWebhookJob> $jobs */
function runWebhookJobs(array $jobs): array
{
    Queue::fake();
    array_walk($jobs, fn (ProcessWebhookJob $job) => $job->handle());

    return Queue::pushed(ProcessWebhookJob::class)->all();
}

it('looks again at the passes of two workflows that ended together', function (string $conclusion, bool $passes) {
    $this->api->update(['last_pushed_sha' => 'abc']);
    workflowRunsOfSuites([['check_suite_id' => 71, 'status' => 'in_progress'], ['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    foreach ([71, 72] as $suite) {
        $payload = checkSuite('acme/api', 'success');
        $payload['check_suite']['id'] = $suite;
        sendGitHub('check_suite', $payload)->assertOk();
    }

    $secondLooks = runWebhookJobs(Queue::pushed(ProcessWebhookJob::class)->all());

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($secondLooks)->toHaveCount(2)->and($secondLooks[0]->delay)->toBe(60);

    workflowRunsOfSuites([['check_suite_id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => $conclusion]]);

    expect(runWebhookJobs($secondLooks))->toBe([]);
    Queue::assertPushed(ProcessCIResultJob::class, $passes ? 1 : 0);
})->with(['both passed' => ['success', true], 'the other failed in the meantime' => ['failure', false], 'somebody cancelled the other' => ['cancelled', false]]);

it('asks again later when GitHub does not say, and starts no second fix of a failure', function (?string $before, bool $passes) {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'last_commit_sha' => 'abc', 'ci_status' => $before, 'ci_retry_count' => 1])->save();
    workflowRunsOfSuites(new RuntimeException('GitHub is down'));
    Queue::fake();
    sendGitHub('check_suite', checkSuite('acme/web', 'success'))->assertOk();

    $looks = runWebhookJobs(runWebhookJobs(Queue::pushed(ProcessWebhookJob::class)->all()));

    expect($looks)->toHaveCount(1)->and($looks[0]->delay)->toBe(300)
        ->and($this->web->refresh()->ci_status)->toBe($before);

    workflowRunsOfSuites([['check_suite_id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => $passes ? 'success' : 'failure']]);
    $this->travel(31)->minutes();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect(runWebhookJobs($looks))->toBe([])->and($this->web->refresh()->ci_status)->toBe($passes ? 'passing' : $before)
        ->and($this->web->ci_retry_count)->toBe($passes ? 0 : 1);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
})->with([
    'a failure that was solved' => ['failing', true],
    'a failure that is still there' => ['failing', false],
    'no answer yet' => [null, true],
]);

it('does not pass a held commit after a push that Yak did not hear of yet', function (array $runsOfNewCommit) {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'running', 'pull_request_url' => null, 'pull_request_number' => null])->save();
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    sendGitHub('check_suite', checkSuite('acme/web', 'success'))->assertOk();
    $secondLooks = runWebhookJobs(Queue::pushed(ProcessWebhookJob::class)->all());

    workflowRunsOfSuites($runsOfNewCommit);
    runWebhookJobs($secondLooks);

    expect($secondLooks)->toHaveCount(1)->and($this->web->refresh()->ci_status)->toBe('running');
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
})->with([
    'its workflows run' => [[['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'in_progress']]],
    'its workflows passed' => [[['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'completed', 'conclusion' => 'success']]],
    'its workflows are not listed yet' => [[]],
]);

it('does not pass a commit at once when GitHub lists the runs of a newer one', function () {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'running'])->save();
    workflowRunsOfSuites([['check_suite_id' => 81, 'head_sha' => 'def', 'status' => 'in_progress']]);

    sendGitHub('check_suite', checkSuite('acme/web', 'success'))->assertOk();

    expect($this->web->refresh()->ci_status)->toBe('running');
});

it('stops asking when GitHub never says', function () {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'failing'])->save();
    workflowRunsOfSuites(new RuntimeException('GitHub is down'));
    Queue::fake();
    sendGitHub('check_suite', checkSuite('acme/web', 'success'))->assertOk();

    for ($jobs = Queue::pushed(ProcessWebhookJob::class)->all(), $runs = 0; $jobs !== []; $runs++) {
        $jobs = runWebhookJobs($jobs);
    }

    expect($runs)->toBe(6);
});

it('opens the pull request of a repository once when two passes come together', function () {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'pull_request_url' => null, 'pull_request_number' => null])->save();
    workflowRunsOfSuites([]);

    foreach ([71, 72] as $suite) {
        $payload = checkSuite('acme/web', 'success');
        $payload['check_suite']['id'] = $suite;
        sendGitHub('check_suite', $payload)->assertOk()->assertWebhookJson(['dispatched' => true]);
    }

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, 1);
});

it('looks only once more at a held pass, because the workflow that still runs reports itself', function () {
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'in_progress']]);
    Queue::fake();
    sendGitHub('check_suite', checkSuite('acme/web', 'success'))->assertOk();

    expect(runWebhookJobs(runWebhookJobs(Queue::pushed(ProcessWebhookJob::class)->all())))->toBe([]);
});

it('does not take checks that run again for a new commit', function (?int $startedMinutesAgo) {
    $this->task->update(['status' => TaskStatus::Success]);
    $this->api->forceFill(['last_pushed_sha' => 'abc', 'last_commit_sha' => 'abc', 'ci_status' => 'passing'])->save();
    $this->api->forceFill(['ci_started_at' => $startedMinutesAgo === null ? null : now()->subMinutes($startedMinutesAgo)])->save();
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'in_progress']]);

    sendGitHub('check_suite', checkSuite('acme/api', 'success'))->assertOk();

    expect($this->api->refresh())->ci_status->toBe('running')->ci_finished_at->toBeNull()
        ->and($this->api->receivedCommitSince('abc', now()->subMinutes(5)))->toBeFalse();
})->with(['checks with a start' => 60, 'checks of a linked pull request' => null]);

it('does not pass a task while another workflow runs or GitHub cannot say', function (array|Throwable $runs) {
    $this->api->update(['last_pushed_sha' => 'abc']);
    workflowRunsOfSuites($runs);

    sendGitHub('check_suite', checkSuite('acme/api', 'success'))->assertOk()->assertWebhookJson(['skipped' => 'other workflows of the commit still run']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'another workflow runs' => [[['check_suite_id' => 72, 'status' => 'queued']]],
    'GitHub does not answer' => [new RuntimeException('GitHub is down')],
]);

it('counts a last workflow that was skipped or neutral as passed', function (string $conclusion) {
    $this->api->update(['last_pushed_sha' => 'abc']);
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => 'success']]);

    sendGitHub('check_suite', checkSuite('acme/api', $conclusion))->assertOk()->assertWebhookJson(['dispatched' => true]);
    sendGitHub('check_suite', checkSuite('acme/web', $conclusion))->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->passed === true);
    expect($this->web->refresh()->ci_status)->toBe('passing');
})->with(['skipped', 'neutral']);

it('keeps the failure of another workflow when the last one was skipped', function (string $conclusion) {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'failing'])->save();
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'completed', 'conclusion' => $conclusion]]);

    sendGitHub('check_suite', checkSuite('acme/web', 'skipped'))->assertOk()->assertWebhookJson(['skipped' => 'another workflow of the commit failed']);

    expect($this->web->refresh()->ci_status)->toBe('failing');
})->with(['failure', 'cancelled', 'action_required']);

it('takes the newer run of a workflow that cancelled its older one', function () {
    $this->web->forceFill(['last_pushed_sha' => 'abc'])->save();
    workflowRunsOfSuites([
        ['id' => 11, 'workflow_id' => 5, 'check_suite_id' => 72, 'status' => 'completed', 'conclusion' => 'cancelled'],
        ['id' => 12, 'workflow_id' => 5, 'check_suite_id' => 73, 'status' => 'completed', 'conclusion' => 'success'],
    ]);

    sendGitHub('check_suite', checkSuite('acme/web', 'skipped'))->assertOk()->assertWebhookJson(['dispatched' => true]);

    expect($this->web->refresh()->ci_status)->toBe('passing');
});

it('does not take a newer run of another workflow for the answer of a cancelled one', function () {
    $this->web->forceFill(['last_pushed_sha' => 'abc', 'ci_status' => 'failing'])->save();
    workflowRunsOfSuites([
        ['id' => 11, 'workflow_id' => 5, 'check_suite_id' => 72, 'status' => 'completed', 'conclusion' => 'cancelled'],
        ['id' => 12, 'workflow_id' => 6, 'check_suite_id' => 73, 'status' => 'completed', 'conclusion' => 'success'],
    ]);

    sendGitHub('check_suite', checkSuite('acme/web', 'skipped'))->assertOk()->assertWebhookJson(['skipped' => 'another workflow of the commit failed']);

    expect($this->web->refresh()->ci_status)->toBe('failing');
});

it('acts on a failed workflow while the others still run', function () {
    $this->api->update(['last_pushed_sha' => 'abc']);
    workflowRunsOfSuites([['check_suite_id' => 72, 'status' => 'in_progress']]);

    sendGitHub('check_suite', checkSuite('acme/api'))->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->passed === false);
});

it('records the checks of a person\'s branch only when a thread has its pull request', function () {
    $this->task->update(['status' => TaskStatus::Success]);
    $payload = checkSuite('acme/api', 'success');
    $payload['check_suite']['head_branch'] = 'fix/sign-up';
    workflowRunsOfSuites([]);

    sendGitHub('check_suite', $payload)->assertOk()->assertWebhookJson(['skipped' => 'not a yak branch']);

    $this->api->forceFill(['branch' => 'fix/sign-up'])->save();
    YakTask::factory()->create(['repo' => $this->api->repo, 'branch_name' => 'fix/sign-up', 'status' => TaskStatus::Running, 'answer_only' => false]);
    sendGitHub('check_suite', $payload)->assertOk()->assertWebhookJson(['dispatched' => true]);

    expect($this->api->refresh()->ci_status)->toBe('passing');
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('starts a turn naming the repo for a sibling comment', function () {
    permitSiblingFeedback();
    config()->set('yak.followup.github_prefixes', '/yak');

    sendGitHub('issue_comment', issueComment('acme/web', '/yak rename the field'))->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job) => $job->threadRepositoryId === $this->web->id
        && str_contains($job->prompt, 'acme/web#188') && str_contains($job->prompt, 'rename the field'));
});

it('passes the commenter\'s login to the sibling turn', function () {
    permitSiblingFeedback();
    config()->set('yak.followup.github_prefixes', '/yak');

    sendGitHub('issue_comment', issueComment('acme/web', '/yak rename the field'))->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job) => $job->commenterLogin === 'sam');
});

it('starts a turn for a sibling review with feedback', function () {
    permitSiblingFeedback();
    sendGitHub('pull_request_review', [
        'action' => 'submitted',
        'review' => ['id' => 9, 'state' => 'changes_requested', 'body' => '/yak Please add a test', 'user' => ['login' => 'sam', 'type' => 'User']],
        'pull_request' => ['number' => 188, 'html_url' => 'https://github.com/acme/web/pull/188'],
        'repository' => ['full_name' => 'acme/web'],
    ])->assertOk();

    Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job) => str_contains($job->prompt, 'Please add a test') && str_contains($job->prompt, 'acme/web#188'));
});

it('ignores sibling reviews without the prefix, including approvals and changes requested', function () {
    config()->set('yak.followup.github_prefixes', '/yak');

    foreach ([['approved', 'LGTM'], ['commented', 'nice'], ['changes_requested', 'Please add a test'], ['changes_requested', '']] as [$state, $body]) {
        sendGitHub('pull_request_review', [
            'action' => 'submitted',
            'review' => ['id' => 9, 'state' => $state, 'body' => $body, 'user' => ['login' => 'sam', 'type' => 'User']],
            'pull_request' => ['number' => 188, 'html_url' => 'https://github.com/acme/web/pull/188'],
            'repository' => ['full_name' => 'acme/web'],
        ])->assertOk();
    }

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('ignores sibling reviews when review triage is disabled', function () {
    config()->set('yak.followup.github_review_triage_enabled', false);

    sendGitHub('pull_request_review', [
        'action' => 'submitted',
        'review' => ['id' => 9, 'state' => 'commented', 'body' => '/yak do it', 'user' => ['login' => 'sam', 'type' => 'User']],
        'pull_request' => ['number' => 188, 'html_url' => 'https://github.com/acme/web/pull/188'],
        'repository' => ['full_name' => 'acme/web'],
    ])->assertOk();

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('ignores bot comments and comments without the prefix', function () {
    config()->set('yak.followup.github_prefixes', '/yak');

    sendGitHub('issue_comment', issueComment('acme/web', '/yak do it', 'Bot'))->assertOk();
    sendGitHub('issue_comment', issueComment('acme/web', 'looks good'))->assertOk();

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('declines a comment on a merged sibling pull request', function () {
    permitSiblingFeedback();
    config()->set('yak.followup.github_prefixes', '/yak');
    config()->set('yak.channels.github.installation_id', 1);
    $this->web->forceFill(['pull_request_state' => 'merged'])->save();
    $service = Mockery::mock(AppService::class)->makePartial();
    $service->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $service->shouldReceive('addReaction')->once();
    $service->shouldReceive('commentOnPullRequest')->once()->withArgs(fn ($installation, $repo, $number, $text) => $repo === 'acme/web' && $number === 188 && str_contains($text, 'already merged'));
    app()->instance(AppService::class, $service);

    sendGitHub('issue_comment', issueComment('acme/web', '/yak more'))->assertOk()->assertWebhookJson(['skipped' => 'pr not open']);

    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('updates only the closed repo row', function () {
    sendGitHub('pull_request', [
        'action' => 'closed',
        'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/188', 'merged' => true, 'number' => 188],
        'repository' => ['full_name' => 'acme/web'],
    ])->assertOk();

    expect($this->web->refresh()->pull_request_state)->toBe('merged')->and($this->api->refresh()->pull_request_state)->toBe('open');
});

it('ignores events on a context repo', function () {
    config()->set('yak.followup.github_prefixes', '/yak');
    $this->docs->forceFill(['pull_request_number' => 3, 'pull_request_url' => 'https://github.com/acme/docs/pull/3'])->save();

    sendGitHub('check_suite', checkSuite('acme/docs', 'failure', 3))->assertOk()->assertWebhookJson(['skipped' => 'context repo']);
    sendGitHub('issue_comment', issueComment('acme/docs', '/yak hi', 'User', 3))->assertOk()->assertWebhookJson(['skipped' => 'context repo']);

    Queue::assertNothingPushed();
});

describe('a thread that took up a pull request it did not open', function () {
    beforeEach(function () {
        permitSiblingFeedback();
        config()->set('yak.followup.github_prefixes', '/yak');

        $this->owner = Thread::factory()->create();
        YakTask::factory()->create(['thread_id' => $this->owner->id, 'repo' => 'acme-api', 'branch_name' => 'yak/thread', 'pr_url' => null]);
        $this->ownerRow = ThreadRepository::factory()->for($this->owner)->withPullRequest(300)->create(['repo' => 'acme-api', 'branch' => 'fix/sign-up', 'pull_request_url' => 'https://github.com/acme/api/pull/300']);

        YakTask::factory()->create(['repo' => 'acme-api', 'pr_url' => 'https://github.com/acme/api/pull/300', 'targets_external_pr' => true]);
    });

    it('starts a turn on that thread for a /yak comment', function () {
        sendGitHub('issue_comment', issueComment('acme/api', '/yak rename the field', number: 300))->assertOk()->assertWebhookJson(['dispatched' => true]);

        Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job) => $job->threadRepositoryId === $this->ownerRow->id && str_contains($job->prompt, 'rename the field'));
        Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    });

    it('starts a turn on that thread for a /yak review', function () {
        sendGitHub('pull_request_review', [
            'action' => 'submitted',
            'review' => ['id' => 9, 'state' => 'commented', 'body' => '/yak Please add a test', 'user' => ['login' => 'sam', 'type' => 'User']],
            'pull_request' => ['number' => 300, 'html_url' => 'https://github.com/acme/api/pull/300'],
            'repository' => ['full_name' => 'acme/api'],
        ])->assertOk();

        Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job) => $job->threadRepositoryId === $this->ownerRow->id);
        Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    });
});
