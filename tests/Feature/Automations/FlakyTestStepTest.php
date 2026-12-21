<?php

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner as GitHubActionsBuildScanner;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\AutomationRunState;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\Steps\CodeStep;
use App\Services\Automations\Steps\FlakyTestStep;
use App\Services\Automations\Steps\StepPayload;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
});

function flakyStepFailure(string $name, string $branch, string $sha, string $build): CIBuildFailure
{
    return new CIBuildFailure(testName: $name, output: "{$name} broke", buildUrl: "https://ci.test/{$build}", buildId: $build, branch: $branch, commitSha: $sha);
}

function scannerReturning(CIBuildFailure ...$failures): void
{
    $scanner = Mockery::mock(CIBuildScanner::class);
    $scanner->shouldReceive('getRecentFailures')->andReturn(collect($failures));
    app()->instance(GitHubActionsBuildScanner::class, $scanner);
}

it('finds the same work as the scanner starts, and writes nothing while finding', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'step-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    FlakyTestClaim::create(['repo' => 'step-repo', 'test_class' => 'Tests\\Feature\\ClaimedTest', 'yak_task_id' => YakTask::factory()->pending()->create(['repo' => 'step-repo'])->id, 'created_at' => now()]);

    scannerReturning(
        flakyStepFailure('Tests\\Feature\\AlphaTest > it a', 'main', 'sha-1', '10'),
        flakyStepFailure('Tests\\Feature\\BetaTest > it b', 'main', 'sha-1', '11'),
        flakyStepFailure('Tests\\Feature\\GammaTest > it c', 'main', 'sha-2', '12'),
        flakyStepFailure('Tests\\Feature\\FeatureOnlyTest > it d', 'feature/x', 'sha-3', '13'),
        flakyStepFailure('Tests\\Feature\\ClaimedTest > it e', 'main', 'sha-4', '14'),
    );

    $step = app(FlakyTestStep::class);
    expect($step)->toBeInstanceOf(CodeStep::class);

    $items = $step->items($repository, [], false, fn (string $line) => null);

    expect($items)->toHaveCount(2)
        ->and(FlakyTestClaim::count())->toBe(1)
        ->and(YakTask::where('source', 'flaky-test')->count())->toBe(0);

    $this->artisan('yak:scan-ci', ['--repo' => 'step-repo'])->assertSuccessful();

    $tasks = YakTask::where('source', 'flaky-test')->orderBy('external_id')->get();

    expect($tasks->pluck('external_id')->all())->toBe(collect($items)->map(fn ($item) => $item->key)->sort()->values()->all());

    foreach ($items as $item) {
        $task = $tasks->firstWhere('external_id', $item->key);

        expect($task->description)->toBe($item->title)
            ->and($task->external_url)->toBe($item->url)
            ->and(json_decode((string) $task->context, true))->toBe(json_decode((string) json_encode($item->facts), true));
    }
});

it('turns the items into one fenced payload for the agent', function () {
    $repository = Repository::factory()->create(['slug' => 'payload-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    scannerReturning(flakyStepFailure('Tests\\Feature\\AlphaTest > it a', 'main', 'sha-1', '10'));

    $payload = StepPayload::text(app(FlakyTestStep::class)->items($repository, [], false, fn (string $line) => null));

    expect($payload)->toStartWith('```')
        ->and($payload)->toContain('"key": "flaky-test:commit:')
        ->and($payload)->toContain('Fix flaky test: Tests\\\\Feature\\\\AlphaTest > it a');
});

it('shows each task the scan starts as a run of the flaky test automation', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'run-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    scannerReturning(flakyStepFailure('Tests\\Feature\\AlphaTest > it a', 'main', 'sha-1', '10'), flakyStepFailure('Tests\\Feature\\GammaTest > it c', 'main', 'sha-2', '12'));

    $this->artisan('yak:scan-ci', ['--repo' => 'run-repo'])->assertSuccessful();

    $runs = AutomationRun::query()->with('automation')->get();
    expect($runs)->toHaveCount(2)
        ->and($runs->pluck('automation.built_in')->unique()->all())->toBe(['flaky-test'])
        ->and($runs->pluck('repository')->unique()->all())->toBe(['run-repo'])
        ->and($runs->pluck('state')->unique()->first())->toBe(AutomationRunState::Running);
});
