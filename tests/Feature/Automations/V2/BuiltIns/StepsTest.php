<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CiFailureQualification;
use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\DeploymentStatus;
use App\Models\Automation;
use App\Models\BranchDeployment;
use App\Models\CiJobFailure;
use App\Models\Connection;
use App\Models\PreviewRepair;
use App\Models\PrReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\Steps\AutomationSteps;
use App\Services\Automations\Steps\CiFailuresStep;
use App\Services\Automations\Steps\CiTimingStep;
use App\Services\Automations\Steps\CodeStep;
use App\Services\Automations\Steps\ConnectionCheckStep;
use App\Services\Automations\Steps\PreviewFailedStep;
use App\Services\Automations\Steps\ReviewFeedbackStep;
use App\Services\Automations\Steps\SentryIssuesStep;
use App\Services\Automations\Steps\StepPayload;
use App\Services\Automations\Steps\WorkItem;
use App\Services\CiFailure\CiFailureQualifier;
use App\Services\CiFailure\CiFailureTaskCreator;
use App\Services\Connections\ConnectionCaller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Channels/Sentry/helpers.php';

function sayInto(array &$lines): Closure
{
    return function (string $line) use (&$lines): void {
        $lines[] = $line;
    };
}

it('lists every step of the library by name, and each one describes itself', function () {
    expect(AutomationSteps::names())->toBe(['ci_timing', 'flaky_tests', 'sentry_issues', 'review_feedback', 'ci_failures', 'preview_failed', 'connection_check', 'script']);

    foreach (AutomationSteps::names() as $name) {
        $step = AutomationSteps::make($name);

        expect($step)->toBeInstanceOf(CodeStep::class)
            ->and($step->name())->toBe($name)
            ->and($step->label())->not->toBe('')
            ->and($step->defaults())->toBeArray()
            ->and(AutomationSteps::settingsFor($name, ['limit' => 9]))->toMatchArray(['limit' => 9]);
    }

    expect(AutomationSteps::exists('nope'))->toBeFalse()
        ->and(fn () => AutomationSteps::make('nope'))->toThrow(InvalidArgumentException::class);
});

it('fences the items as JSON for the agent', function () {
    $text = StepPayload::text([new WorkItem('k1', 'A "quoted" title', 'https://x.test/1', ['n' => 1])]);

    expect($text)->toStartWith('```')->toContain('"key": "k1"')->toContain('"n": 1')->toContain('https://x.test/1');
});

it('finds the CI jobs slower than the limit, slowest first', function () {
    $repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('listCheckRuns')->once()->with(Mockery::any(), 'acme/api', 'main')->andReturn([
        ['name' => 'Fast', 'status' => 'completed', 'conclusion' => 'success', 'url' => 'https://ci/1', 'startedAt' => '2026-01-01T10:00:00Z', 'completedAt' => '2026-01-01T10:02:00Z', 'title' => null],
        ['name' => 'Slow', 'status' => 'completed', 'conclusion' => 'success', 'url' => 'https://ci/2', 'startedAt' => '2026-01-01T10:00:00Z', 'completedAt' => '2026-01-01T10:20:00Z', 'title' => null],
        ['name' => 'Slower', 'status' => 'completed', 'conclusion' => 'success', 'url' => 'https://ci/3', 'startedAt' => '2026-01-01T10:00:00Z', 'completedAt' => '2026-01-01T10:45:00Z', 'title' => null],
        ['name' => 'Running', 'status' => 'in_progress', 'conclusion' => null, 'url' => null, 'startedAt' => '2026-01-01T10:00:00Z', 'completedAt' => null, 'title' => null],
    ]);

    $items = (new CiTimingStep($github))->items($repository, ['limit' => 1], false, fn () => null);

    expect($items)->toHaveCount(1)->and($items[0]->facts)->toMatchArray(['job' => 'Slower', 'seconds' => 2700]);
});

it('says so when CI cannot be read', function () {
    $repository = Repository::factory()->create(['github_full_name' => 'acme/api']);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('listCheckRuns')->andThrow(new ConnectionException('timeout'));
    $said = [];

    expect((new CiTimingStep($github))->items($repository, [], false, sayInto($said)))->toBe([])
        ->and($said[0])->toContain('Could not read the CI jobs');
});

it('finds the Sentry issues over the threshold of the repository, most frequent first, without the ones Yak has', function () {
    configureSentryAlerts();
    $repository = linkedRepository(['slug' => 'acme/api', 'sentry_projects' => ['backend']]);
    YakTask::factory()->create(['source' => 'sentry', 'repo' => 'acme/api', 'external_id' => '2']);

    Http::fake(function (Request $request) {
        $url = $request->url();

        return match (true) {
            str_contains($url, '/projects/') => Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend']]),
            str_contains($url, '/events/latest/') => Http::response(['entries' => []]),
            default => Http::response([
                ['id' => '1', 'title' => 'First', 'culprit' => 'app/a.php', 'permalink' => 'https://sentry.io/1', 'level' => 'error', 'count' => '50'],
                ['id' => '2', 'title' => 'Has a task', 'culprit' => 'app/b.php', 'permalink' => 'https://sentry.io/2', 'level' => 'error', 'count' => '40'],
                ['id' => '3', 'title' => 'Third', 'culprit' => 'app/c.php', 'permalink' => 'https://sentry.io/3', 'level' => 'error', 'count' => '30'],
            ]),
        };
    });

    $items = app(SentryIssuesStep::class)->items($repository, ['limit' => 5], false, fn () => null);

    expect(array_map(fn (WorkItem $item): string => $item->key, $items))->toBe(['1', '3'])
        ->and($items[0]->url)->toBe('https://sentry.io/1');
    // The limit of the policy is the number of issues over the threshold; the step takes at most its own limit.
    expect(app(SentryIssuesStep::class)->items($repository, ['limit' => 1], false, fn () => null))->toHaveCount(1);
});

it('has an item for the week when the reviews got feedback, and none otherwise', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $said = [];

    expect(app(ReviewFeedbackStep::class)->items($repository, [], false, sayInto($said)))->toBe([])
        ->and($said)->toBe(['There was no feedback on the reviews in the last four weeks.']);

    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'submitted_at' => now()->subDays(6), 'created_at' => now()->subDays(6)]);
    PrTeammateReviewThread::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 4, 'commented_at' => now()->subDays(5)]);

    $items = app(ReviewFeedbackStep::class)->items($repository, [], false, fn () => null);

    expect($items)->toHaveCount(1)->and($items[0]->key)->toStartWith('tune-pr-reviews-')->and($items[0]->facts['weeks'])->toBe(4);
});

it('finds the default-branch CI failures that qualify, one for each job', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'default_branch' => 'main']);
    $lint = CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'main', 'job_name' => 'Lint']);
    CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'main', 'job_name' => 'Lint']);
    $stale = CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'main', 'job_name' => 'Build']);
    CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'feature/x', 'job_name' => 'Other']);
    CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'main', 'job_name' => 'Resolved', 'resolved_at' => now(), 'resolution' => 'green']);

    $qualifier = Mockery::mock(CiFailureQualifier::class);
    $qualifier->shouldReceive('qualify')->andReturnUsing(fn (Repository $r, CiJobFailure $failure) => new CiFailureQualification($failure->job_name === 'Lint', 'default_branch', collect([$failure])));

    $creator = Mockery::mock(CiFailureTaskCreator::class);
    $creator->shouldReceive('gather')->andReturn(['excerpts' => [7 => 'boom'], 'author' => 'octocat']);

    $items = (new CiFailuresStep($qualifier, $creator, Mockery::mock(AppService::class)))->items($repository, [], false, fn () => null);

    expect($items)->toHaveCount(1)->and($items[0]->facts['job_name'])->toBe('Lint')
        ->and($items[0]->facts['excerpts'])->toBe([7 => 'boom'])->and($items[0]->facts['author'])->toBe('octocat')->and($items[0]->facts['contains_fix'])->toBe([])->and($items[0]->title)->toBe('Lint is failing on main');
    expect($lint->job_url)->toBe($items[0]->url);
    expect($stale->exists)->toBeTrue();
});

it('finds the previews that failed lately and were not investigated at their commit', function () {
    $repository = Repository::factory()->create(['deployments_enabled' => true]);
    $fresh = BranchDeployment::factory()->for($repository)->failed('deploy: boom')->create(['current_commit_sha' => 'aaa', 'status' => DeploymentStatus::Failed]);
    $investigated = BranchDeployment::factory()->for($repository)->failed('deploy: again')->create(['current_commit_sha' => 'bbb', 'status' => DeploymentStatus::Failed]);
    $old = BranchDeployment::factory()->for($repository)->failed('deploy: old')->create(['current_commit_sha' => 'ccc', 'status' => DeploymentStatus::Failed]);
    $old->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
    $repair = PreviewRepair::factory()->create(['repository_id' => $repository->id]);
    DB::table('preview_repair_deployments')->insert(['preview_repair_id' => $repair->id, 'branch_deployment_id' => $investigated->id, 'head_sha' => 'bbb', 'failed_at' => now()]);

    $items = app(PreviewFailedStep::class)->items($repository, [], false, fn () => null);

    expect($items)->toHaveCount(1)->and($items[0]->facts['deployment_id'])->toBe($fresh->id);
});

it('reads the number of a connection and has an item when it is over the limit', function () {
    $repository = Repository::factory()->create();
    $connection = Connection::factory()->create(['name' => 'Analytics', 'tools' => [['name' => 'report', 'annotations' => ['readOnlyHint' => true]]]]);
    $person = User::factory()->create();
    $caller = Mockery::mock(ConnectionCaller::class);
    $caller->shouldReceive('call')->withArgs(fn (Connection $called, ?User $as) => $as?->is($person) === true)->andReturn(new ConnectionAnswer('{"total": 120}', false));
    $this->app->instance(ConnectionCaller::class, $caller);
    $settings = ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => $person->id];

    $over = app(ConnectionCheckStep::class)->items($repository, [...$settings, 'above' => 100], false, fn () => null);
    $under = app(ConnectionCheckStep::class)->items($repository, [...$settings, 'above' => 200], false, fn () => null);

    expect($over)->toHaveCount(1)->and($over[0]->facts['reading'])->toBe(120.0)->and($under)->toBe([]);
});

it('never calls a tool that can change something, nor a connection the person may not use', function (array $tools, string $access, string $sentence) {
    $connection = Connection::factory()->create(['name' => 'Analytics', 'access' => $access, 'tools' => $tools]);
    $caller = Mockery::mock(ConnectionCaller::class);
    $caller->shouldNotReceive('call');
    $this->app->instance(ConnectionCaller::class, $caller);
    $said = [];

    $items = app(ConnectionCheckStep::class)->items(Repository::factory()->create(), ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => User::factory()->create()->id], false, sayInto($said));

    expect($items)->toBe([])->and($said[0])->toContain($sentence);
})->with([
    'a write tool' => [[['name' => 'report']], 'everyone', 'may only read'],
    'a connection for others' => [[['name' => 'report', 'annotations' => ['readOnlyHint' => true]]], 'chosen', 'not available'],
]);

it('runs a check step as the person the automation acts for, whatever the card says', function () {
    $owner = User::factory()->create();
    $connection = Connection::factory()->create(['tools' => [['name' => 'report', 'annotations' => ['readOnlyHint' => true]]]]);
    $repository = Repository::factory()->create(['slug' => 'acme/checked']);
    $automation = Automation::factory()->create(['created_by_user_id' => $owner->id, 'steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => User::factory()->create()->id]]]]);
    $caller = Mockery::mock(ConnectionCaller::class);
    $caller->shouldReceive('call')->once()->withArgs(fn (Connection $called, ?User $as) => $as?->is($owner) === true)->andReturn(new ConnectionAnswer('{"total": 5}', false));
    $this->app->instance(ConnectionCaller::class, $caller);

    app(AutomationStepGate::class)->run($automation, $repository->slug, false);
});

it('says when the check has nothing to read', function () {
    $said = [];

    expect(app(ConnectionCheckStep::class)->items(Repository::factory()->create(), [], false, sayInto($said)))->toBe([])
        ->and($said[0])->toContain('no connection');
});
