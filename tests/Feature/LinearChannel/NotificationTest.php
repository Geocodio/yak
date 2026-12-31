<?php

use App\Channels\Linear\NotificationDriver;
use App\Channels\Linear\SessionPlan;
use App\Channels\Linear\SessionPlanStage;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/** @param  list<array<string, mixed>>  $states */
function linearchannelFakeStates(array $states = [], int $status = 200): void
{
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => str_contains($request['query'], 'team { states {')
        ? Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => $states]]]]], $status)
        : Http::response(['data' => ['issueUpdate' => ['success' => true]]])]);
}

/** @param  array<string, mixed>  $attributes */
function linearchannelLinkedTask(array $attributes = []): YakTask
{
    $task = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-n', 'context' => json_encode(['linear_issue_id' => 'issue-n']), ...$attributes]);
    linkLinearIssue($task);

    return $task;
}

/** @return list<array<string, mixed>> */
function linearchannelSent(string $key): array
{
    return Http::recorded()->map(fn (array $pair): mixed => data_get($pair[0]->data(), "variables.{$key}"))->filter()->values()->all();
}

/** @return list<string> */
function linearchannelPlan(): array
{
    return array_column(collect(linearchannelSent('input.plan'))->last(), 'status');
}

it('posts each notification as the matching kind of activity', function (NotificationType $type, string $activity) {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    $task = linearchannelLinkedTask(['status' => TaskStatus::Running]);

    app(NotificationDriver::class)->send($task, $type, 'The message.');

    expect(linearchannelSent('input.content'))->toBe([['type' => $activity, 'body' => 'The message.']])
        ->and(linearchannelSent('input.agentSessionId'))->toBe(['session-n']);
})->with([
    [NotificationType::Progress, 'thought'],
    [NotificationType::Result, 'response'],
    [NotificationType::Cancelled, 'response'],
    [NotificationType::Error, 'error'],
    [NotificationType::Expiry, 'error'],
    [NotificationType::Clarification, 'elicitation'],
    [NotificationType::HeldStep, 'elicitation'],
    [NotificationType::Reminder, 'elicitation'],
]);

it('keeps a finished session complete when a later notice is an error', function () {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    $task = linearchannelLinkedTask(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/org/repo/pull/1']);

    app(NotificationDriver::class)->send($task, NotificationType::Error, 'The walkthrough video could not be rendered.');

    expect(array_column(linearchannelSent('input.content'), 'type'))->toBe(['response'])
        ->and(linearchannelSent('input.plan'))->toBe([]);
});

it('moves the ticket to done on a result only when the task has no pull request', function (?string $pullRequest, array $states) {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    config()->set('yak.channels.linear.done_state_id', 'done-state');
    $task = linearchannelLinkedTask(['pr_url' => $pullRequest]);

    app(NotificationDriver::class)->send($task, NotificationType::Result, 'Done');

    expect(linearchannelSent('stateId'))->toBe($states);
})->with([
    'answered' => [null, ['done-state']],
    'with a pull request' => ['https://github.com/org/repo/pull/9', []],
]);

it('sends nothing without a connection or a session', function (bool $isConnected, ?string $session) {
    if ($isConnected) {
        LinearOauthConnection::factory()->create();
    }
    $task = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => $session]);
    $driver = app(NotificationDriver::class);

    $driver->send($task, NotificationType::Progress, 'should not be sent');
    $driver->sendToSession((string) $session, $task, NotificationType::Progress, 'nor this');
    $driver->postAgentActivity((string) $session, 'error', 'nor this');
    $driver->postAction((string) $session, 'nor this');

    Http::assertNothingSent();
})->with([
    'no connection' => [false, 'session-n'],
    'no session' => [true, null],
]);

it('posts a freeform activity and an action with or without a result', function () {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    $driver = app(NotificationDriver::class);

    $driver->postAgentActivity('session-ad-hoc', 'error', 'Not supported here.');
    $driver->postAction('session-ad-hoc', 'Opened pull request', 'https://github.com/org/repo/pull/42');
    $driver->postAction('session-ad-hoc', 'Started analysis');

    expect(linearchannelSent('input.content'))->toBe([
        ['type' => 'error', 'body' => 'Not supported here.'],
        ['type' => 'action', 'action' => 'Opened pull request', 'result' => 'https://github.com/org/repo/pull/42'],
        ['type' => 'action', 'action' => 'Started analysis', 'result' => null],
    ]);
});

it('shows the step that the agent is on in the session plan', function () {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    $task = linearchannelLinkedTask(['status' => TaskStatus::Running]);

    app(NotificationDriver::class)->send($task, NotificationType::Progress, 'Exploring the codebase.');

    expect(linearchannelPlan())->toBe(['inProgress', 'pending', 'pending'])
        ->and(linearchannelSent('input.plan')[0][2]['content'])->toBe('Open a pull request');
});

it('cancels the steps that an answer or a stop leaves out, and builds no plan for research', function () {
    $task = YakTask::factory()->create(['source' => 'linear', 'status' => TaskStatus::AwaitingCi]);
    $answered = YakTask::factory()->success()->create(['pr_url' => null]);
    $research = YakTask::factory()->create(['mode' => TaskMode::Research]);
    $statuses = fn (SessionPlanStage $stage): array => array_column((array) SessionPlan::build($task, $stage), 'status');

    expect($statuses(SessionPlanStage::Answered))->toBe(['completed', 'canceled', 'canceled'])
        ->and($statuses(SessionPlanStage::AwaitingCi))->toBe(['completed', 'inProgress', 'pending'])
        ->and($statuses(SessionPlanStage::Stopped))->toBe(['completed', 'canceled', 'canceled'])
        ->and(SessionPlan::build($research, SessionPlanStage::Working))->toBeNull()
        ->and(SessionPlanStage::forTask($answered, NotificationType::Result))->toBe(SessionPlanStage::Answered)
        ->and(SessionPlanStage::forTask(YakTask::factory()->success()->make(), NotificationType::Result))->toBeNull();
});

it('ends a green CI run with the pull request and finishes even when the review state cannot be read', function () {
    LinearOauthConnection::factory()->create();
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 99999);
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/graphql' => Http::response(['data' => []]),
        'api.github.com/app' => Http::response(['slug' => 'yak']),
        'api.github.com/repos/*' => Http::response(['number' => 7, 'html_url' => 'https://github.com/org/lin-repo/pull/7']),
    ]);
    linearchannelFakeStates(status: 500);
    Process::fake(['*' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/lin-repo', 'path' => '/home/yak/repos/lin-repo']);
    $task = linearchannelLinkedTask(['repo' => 'org/lin-repo', 'status' => TaskStatus::AwaitingCi, 'branch_name' => 'yak/LIN-7', 'attempts' => 1]);

    (new ProcessCIResultJob($task, true))->handle();

    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and(array_column(linearchannelSent('input.content'), 'type'))->toBe(['action', 'response'])
        ->and(linearchannelSent('input.addedExternalUrls'))->toBe([[['label' => 'Pull request', 'url' => 'https://github.com/org/lin-repo/pull/7']]])
        ->and(linearchannelPlan())->toBe(['completed', 'completed', 'completed'])
        ->and(linearchannelSent('stateId'))->toBe([]);
});

it('reports a CI failure as a retry or as the end', function (int $attempts, string $activity, array $plan) {
    LinearOauthConnection::factory()->create();
    linearchannelFakeStates();
    Queue::fake([RetryYakJob::class]);
    config()->set('yak.max_attempts', 2);
    Repository::factory()->create(['slug' => 'org/lin-repo']);
    $task = linearchannelLinkedTask(['repo' => 'org/lin-repo', 'status' => TaskStatus::AwaitingCi, 'attempts' => $attempts]);
    SessionPlan::build($task, SessionPlanStage::AwaitingCi);

    (new ProcessCIResultJob($task, false, 'Tests failed'))->handle();

    expect(collect(linearchannelSent('input.content'))->last()['type'])->toBe($activity)
        ->and(linearchannelPlan())->toBe($plan);
    if ($activity === 'thought') {
        expect(collect(linearchannelSent('input.plan'))->last()[1]['content'])->toContain('attempt 2');
    }
})->with([
    'a retry' => [1, 'thought', ['completed', 'inProgress', 'pending']],
    'the last attempt' => [3, 'error', ['completed', 'canceled', 'canceled']],
]);

it('moves the ticket when work starts or a pull request opens', function (string $moment, ?string $configured, bool $mayMove, array $states, array $moved, int $lookups) {
    LinearOauthConnection::factory()->create(['move_issues_to_started_state' => $mayMove]);
    linearchannelFakeStates(array_map(fn (array $state): array => ['id' => $state[0], 'name' => $state[1], 'type' => $state[2], 'position' => $state[3]], $states));
    config()->set('yak.channels.linear.' . ($moment === 'started' ? 'started_state_id' : 'in_review_state_id'), $configured);
    $task = linearchannelLinkedTask();
    $sync = app(LinearIssueSync::class);

    $moment === 'started' ? $sync->workStarted($task) : $sync->pullRequestOpened($task, 'https://github.com/org/repo/pull/7');

    expect(linearchannelSent('stateId'))->toBe($moved)
        ->and(linearchannelSent('issueId'))->toHaveCount($lookups + count($moved));
})->with(function () {
    $states = [['state-todo', 'Todo', 'unstarted', 1], ['state-review', 'In Review', 'started', 3], ['state-progress', 'In Progress', 'started', 2]];

    return [
        'configured started state' => ['started', 'configured', false, $states, ['configured'], 0],
        'started state of the team' => ['started', null, true, $states, ['state-progress'], 1],
        'no started state in the team' => ['started', null, true, [['state-done', 'Done', 'completed', 1]], [], 1],
        'moving is off' => ['started', null, false, $states, [], 0],
        'configured review state' => ['review', 'configured', false, $states, ['configured'], 0],
        'review state of the team' => ['review', null, true, $states, ['state-review'], 1],
        'review with moving off' => ['review', null, false, $states, [], 0],
    ];
});
