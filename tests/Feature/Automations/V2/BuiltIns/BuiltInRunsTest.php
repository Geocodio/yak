<?php

use App\Channels\Sentry\SentryIssueIntake;
use App\Channels\Sentry\SentryPolicy;
use App\DataTransferObjects\TaskDescription;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInRuns;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    Queue::fake();
});

it('records a run on the board for the task an engine started', function () {
    $person = User::factory()->create();
    $task = YakTask::factory()->create(['source' => 'flaky-test', 'repo' => 'acme/api', 'external_id' => 'flaky-test:commit:abc', 'description' => 'Fix flaky test: AlphaTest', 'context' => json_encode(['commit_sha' => 'abc']), 'responsible_user_id' => $person->id]);

    $run = app(BuiltInRuns::class)->started(BuiltInAutomation::FlakyTests, $task);

    $automation = Automation::query()->where('built_in', 'flaky-test')->sole();
    expect($run->automation_id)->toBe($automation->id)
        ->and($run->state)->toBe(AutomationRunState::Running)
        ->and($run->reason)->toBe(AutomationRunReason::Time)
        ->and($run->repository)->toBe('acme/api')
        ->and($run->acts_for_user_id)->toBe($person->id)
        ->and($run->thread_id)->toBe($task->thread_id)
        ->and($run->headline)->toBe('Fix flaky test: AlphaTest')
        ->and($run->payload)->toContain('flaky-test:commit:abc')->toContain('"commit_sha": "abc"')
        ->and($run->started_at)->not->toBeNull();
});

it('ends the run with the task: a PR is a result, no change is quiet, a failure is failed', function (TaskStatus $end, ?string $pullRequest, AutomationRunState $state) {
    $task = YakTask::factory()->running()->create(['source' => 'sentry', 'pr_url' => null]);
    $run = app(BuiltInRuns::class)->started(BuiltInAutomation::SentryIssues, $task);

    $task->update(['pr_url' => $pullRequest]);
    $task->update(['status' => $end]);

    expect($run->fresh()->state)->toBe($state)
        ->and($run->fresh()->finished_at)->not->toBeNull();
})->with([
    'a PR' => [TaskStatus::Success, 'https://github.com/acme/api/pull/9', AutomationRunState::Result],
    'nothing to change' => [TaskStatus::Success, null, AutomationRunState::Quiet],
    'a failure' => [TaskStatus::Failed, null, AutomationRunState::Failed],
]);

it('does not pause the automation when its runs fail, and leaves other tasks alone', function () {
    $task = YakTask::factory()->running()->create(['source' => 'ci-failure']);
    app(BuiltInRuns::class)->started(BuiltInAutomation::CiFailures, $task);
    $task->update(['status' => TaskStatus::Failed]);

    $other = YakTask::factory()->running()->create(['source' => 'slack']);
    $other->update(['status' => TaskStatus::Failed]);

    expect(Automation::query()->where('built_in', 'ci-failure')->sole()->is_active)->toBeTrue()
        ->and(AutomationRun::query()->count())->toBe(1);
});

it('does not stop an engine when the run cannot be recorded', function () {
    $task = YakTask::factory()->create(['source' => 'flaky-test']);
    $broken = Mockery::mock(BuiltInAutomations::class);
    $broken->shouldReceive('row')->andThrow(new RuntimeException('no row'));
    $this->app->instance(BuiltInAutomations::class, $broken);

    expect(app(BuiltInRuns::class)->started(BuiltInAutomation::FlakyTests, $task))->toBeNull();
});

it('adds the words of the team to the prompt of the engine, only when there are any', function () {
    $builtIns = app(BuiltInAutomations::class);
    $task = YakTask::factory()->create(['source' => 'flaky-test', 'repo' => 'acme/api', 'context' => json_encode(['tests' => [['test_name' => 'AlphaTest', 'test_class' => 'AlphaTest', 'failure_output' => 'boom']], 'commit_sha' => 'abc'])]);

    expect(YakPromptBuilder::taskPrompt($task->fresh(), ['tests' => [['test_name' => 'AlphaTest', 'test_class' => 'AlphaTest', 'failure_output' => 'boom']]]))->not->toContain('Instructions from the team');

    $builtIns->row(BuiltInAutomation::FlakyTests)->update(['prompt' => 'Never touch the billing tests.', 'repository_notes' => ['acme/api' => 'Use Pest, not PHPUnit.']]);
    $prompt = YakPromptBuilder::taskPrompt($task->fresh(), []);

    expect($prompt)->toContain('Instructions from the team for this job')->toContain('Never touch the billing tests.')->toContain('Use Pest, not PHPUnit.');
});

it('records a run when a Sentry issue starts a task', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api']);

    $result = app(SentryIssueIntake::class)->handle(new TaskDescription('Boom', 'Fix it', 'sentry', '555', 'acme/api', ['culprit' => 'app/Checkout.php', 'error' => 'Boom', 'sentry_issue_url' => 'https://sentry.io/i/555']), $repository);

    expect($result->outcome)->toBe('created');
    $run = AutomationRun::query()->sole();
    expect($run->automation->built_in)->toBe('sentry')
        ->and($run->reason)->toBe(AutomationRunReason::Call)
        ->and($run->repository)->toBe('acme/api')
        ->and($run->payload)->toContain('555');
    Queue::assertPushed(RunYakJob::class);
});

it('holds Sentry issues to the runs a day of the Sentry job, not to the older Sentry policy limit', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'sentry_policy' => ['dailyLimit' => 5]]);
    app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 1]]);
    $issue = fn (string $id): TaskDescription => new TaskDescription('Boom', 'Fix it', 'sentry', $id, 'acme/api', ['culprit' => 'app/Checkout.php', 'error' => 'Boom', 'sentry_issue_url' => '']);

    expect(app(SentryIssueIntake::class)->handle($issue('601'), $repository)->outcome)->toBe('created')
        ->and(app(SentryIssueIntake::class)->handle($issue('602'), $repository)->outcome)->toBe('over_daily_limit');
});

it('records no run for an issue that is turned off', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);

    $result = app(SentryIssueIntake::class)->handle(new TaskDescription('Boom', 'Fix it', 'sentry', '556', 'acme/api', ['culprit' => 'app/Checkout.php', 'error' => 'Boom', 'sentry_issue_url' => '']), $repository);

    expect($result->outcome)->toBe('turned_off')->and(AutomationRun::query()->count())->toBe(0);
});

it('reads the caps of preview repair from the guardrails of its automation', function () {
    $repository = Repository::factory()->create(['deployments_enabled' => true]);
    app(BuiltInAutomations::class)->row(BuiltInAutomation::PreviewRepairs)->update(['daily_limit' => 1]);

    $report = fn (string $reason): ?YakTask => (function () use ($repository, $reason) {
        app(PreviewFailureReporter::class)->report(BranchDeployment::factory()->for($repository)->failed($reason)->create(['current_commit_sha' => fake()->sha1(), 'status' => DeploymentStatus::Failed]));

        return YakTask::query()->latest('id')->first();
    })();

    $report('deploy: first cause');
    $report('lifecycle: another cause entirely');

    expect(YakTask::query()->where('source', 'preview-repair')->count())->toBe(1)
        ->and(AutomationRun::query()->count())->toBe(1)
        ->and(AutomationRun::query()->sole()->automation->built_in)->toBe('preview-repair');
});

it('holds Sentry issues to the runs per day on the Sentry board, and keeps it and the team Sentry limit as one number', function () {
    $builtIns = app(BuiltInAutomations::class);
    $repository = Repository::factory()->create(['slug' => 'acme/sentried']);
    $row = $builtIns->row(BuiltInAutomation::SentryIssues);
    $admin = User::factory()->admin()->create();

    app(AutomationVersions::class)->save($row, ['daily_limit' => 2], $admin);

    expect($builtIns->sentryDailyLimit($repository))->toBe(2)
        ->and(SentryPolicy::global()->values['dailyLimit'])->toBe(2);

    $this->actingAs($admin)->put(route('automations.built-in.sentry-policy.update'), [...SentryPolicy::global()->values, 'dailyLimit' => 7])->assertRedirect();

    expect($builtIns->sentryDailyLimit($repository))->toBe(7)
        ->and($repository->forceFill(['sentry_policy' => ['dailyLimit' => 3]])->save())->toBeTrue()
        ->and($builtIns->sentryDailyLimit($repository->fresh()))->toBe(3);
});
