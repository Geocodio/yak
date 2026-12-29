<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CiFailureQualification;
use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\CiFailureClaim;
use App\Models\CiJobFailure;
use App\Models\Connection;
use App\Models\PreviewRepair;
use App\Models\PrReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\Steps\AutomationSteps;
use App\Services\Automations\Steps\CiFailuresStep;
use App\Services\Automations\Steps\CiTimingStep;
use App\Services\Automations\Steps\CodeStep;
use App\Services\Automations\Steps\ConnectionCheckStep;
use App\Services\Automations\Steps\PreviewFailedStep;
use App\Services\Automations\Steps\ReviewFeedbackStep;
use App\Services\Automations\Steps\SentryIssuesStep;
use App\Services\Automations\Steps\WorkItem;
use App\Services\CiFailure\CiFailureQualifier;
use App\Services\CiFailure\CiFailureTaskCreator;
use App\Services\Connections\ConnectionCaller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Channels/Sentry/helpers.php';

require_once __DIR__ . '/cases.php';

/** Records the sentences a step says. */
function builtInsAreaSay(array &$said): Closure
{
    return function (string $line) use (&$said): void {
        $said[] = $line;
    };
}

/**
 * @param  list<WorkItem>  $items
 * @return list<string>
 */
function builtInsAreaKeys(array $items): array
{
    return array_map(fn (WorkItem $item): string => $item->key, $items);
}

function builtInsAreaCheckRun(string $name, ?int $seconds): array
{
    return ['name' => $name, 'status' => $seconds === null ? 'in_progress' : 'completed', 'conclusion' => $seconds === null ? null : 'success', 'url' => "https://ci.test/{$name}", 'title' => null,
        'startedAt' => '2026-01-01T10:00:00Z', 'completedAt' => $seconds === null ? null : CarbonImmutable::parse('2026-01-01T10:00:00Z')->addSeconds($seconds)->toIso8601ZuluString()];
}

it('finds work with each code step of the library', function (): void {
    builtInsAreaCases($this, [
        'describes every step of the library with its name, label and settings' => [function (): void {
            $defaults = [
                'ci_timing' => ['slow_after_seconds' => 600, 'limit' => 5],
                'flaky_tests' => ['window_hours' => 48],
                'sentry_issues' => ['limit' => 5],
                'review_feedback' => [],
                'ci_failures' => ['limit' => 3],
                'preview_failed' => ['within_hours' => 24, 'limit' => 3],
                'connection_check' => ['connection_id' => null, 'tool' => null, 'arguments' => [], 'path' => null, 'above' => null, 'below' => null],
            ];

            foreach (AutomationSteps::names() as $name) {
                $step = AutomationSteps::make($name);

                expect($step)->toBeInstanceOf(CodeStep::class)
                    ->and($step->name())->toBe($name)
                    ->and($step->label())->not->toBe('')
                    ->and(AutomationSteps::settingsFor($name, ['limit' => 9]))->toMatchArray(['limit' => 9]);

                if (isset($defaults[$name])) {
                    expect($step->defaults())->toBe($defaults[$name]);
                }
            }

            expect(fn () => AutomationSteps::make('nope'))->toThrow(InvalidArgumentException::class, 'There is no step named nope.');
        }],

        'finds the CI jobs slower than the limit, slowest first' => [function (): void {
            $repository = Repository::factory()->make(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
            $github = Mockery::mock(AppService::class);
            $github->shouldReceive('listCheckRuns')->with(Mockery::any(), 'acme/api', 'main')->andReturn([
                builtInsAreaCheckRun('At the limit', 600),
                builtInsAreaCheckRun('Just over', 601),
                builtInsAreaCheckRun('Slower', 2700),
                builtInsAreaCheckRun('Running', null),
            ]);
            $step = new CiTimingStep($github);

            $items = $step->items($repository, [], false, fn () => null);

            expect(builtInsAreaKeys($items))->toBe(['ci-timing:acme/api:Slower', 'ci-timing:acme/api:Just over'])
                ->and($items[0])->title->toBe('Slower took 45 minutes')->url->toBe('https://ci.test/Slower')->facts->toBe(['job' => 'Slower', 'seconds' => 2700, 'conclusion' => 'success'])
                ->and($step->items($repository, ['limit' => 0], false, fn () => null))->toHaveCount(1);
        }],

        'says so when CI cannot be read' => [function (): void {
            $github = Mockery::mock(AppService::class);
            $github->shouldReceive('listCheckRuns')->andThrow(new ConnectionException('timeout'));
            $said = [];

            expect((new CiTimingStep($github))->items(Repository::factory()->make(['slug' => 'acme/api']), [], false, builtInsAreaSay($said)))->toBe([])
                ->and($said)->toBe(['Could not read the CI jobs of acme/api: timeout']);
        }],

        'finds the Sentry issues of all linked projects, most frequent first, without the ones Yak has or code cannot fix' => [function (): void {
            configureSentryAlerts();
            $repository = linkedRepository(['slug' => 'acme/api', 'sentry_projects' => ['backend', 'worker']]);
            YakTask::factory()->create(['source' => 'sentry', 'repo' => 'acme/api', 'external_id' => '2']);
            $issue = fn (string $id, int $count, array $more = []): array => ['id' => $id, 'title' => "Issue {$id}", 'culprit' => 'app/a.php', 'permalink' => "https://sentry.io/{$id}", 'level' => 'error', 'count' => (string) $count, ...$more];

            Http::fake([
                SENTRY_API . '/projects/*' => Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend'], ['id' => '22', 'slug' => 'worker', 'name' => 'Worker']]),
                SENTRY_API . '/issues/*/events/latest/' => Http::response(['entries' => []]),
                SENTRY_API . '/issues/?*' => function (Request $request) use ($issue) {
                    if (str_contains($request->url(), 'project=22')) {
                        return Http::response([$issue('4', 45)]);
                    }

                    return str_contains($request->url(), 'cursor=next')
                        ? Http::response([$issue('3', 30)])
                        : Http::response([$issue('1', 50), $issue('2', 48), $issue('5', 47, ['title' => 'RedisException']), $issue('6', 46, ['culprit' => 'font-src'])], 200, ['Link' => '<https://us.sentry.io/x>; rel="next"; results="true"; cursor="next"']);
                },
            ]);

            $step = app(SentryIssuesStep::class);
            $items = $step->items($repository, ['limit' => 1], false, fn () => null);

            expect(builtInsAreaKeys($items))->toBe(['1'])
                ->and($items[0]->url)->toBe('https://sentry.io/1')
                ->and(sentrySent('GET', 'cursor=next'))->toBe([])
                ->and(builtInsAreaKeys($step->items($repository, [], false, fn () => null)))->toBe(['1', '4', '3']);
        }],

        'says so when Sentry cannot be read' => [function (): void {
            configureSentryAlerts();
            Http::fake([
                SENTRY_API . '/projects/*' => Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend']]),
                SENTRY_API . '/issues/*' => Http::response(['detail' => 'no'], 500),
            ]);
            $said = [];

            expect(app(SentryIssuesStep::class)->items(linkedRepository(['slug' => 'acme/api']), [], false, builtInsAreaSay($said)))->toBe([])
                ->and($said)->toHaveCount(1)
                ->and($said[0])->toStartWith('Could not read Sentry for acme/api: ');
        }],

        'has an item for the week when the reviews got feedback, and none otherwise' => [function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true]);
            $step = app(ReviewFeedbackStep::class);
            $said = [];

            expect($step->items($repository, [], false, builtInsAreaSay($said)))->toBe([])
                ->and($said)->toBe(['There was no feedback on the reviews in the last four weeks.']);

            $pullRequest = ['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42'];
            PrReview::factory()->create([...$pullRequest, 'submitted_at' => now()->subDays(6), 'created_at' => now()->subDays(6)]);
            PrTeammateReviewThread::factory()->create([...$pullRequest, 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 4, 'commented_at' => now()->subDays(5)]);

            $items = $step->items($repository, [], false, fn () => null);

            expect(builtInsAreaKeys($items))->toBe(['tune-pr-reviews-' . now()->format('o-\WW')])
                ->and($items[0])->title->toBe('Tune PR reviews')->url->toBeNull()->facts->toBe(['tune_pr_reviews' => true, 'window_end' => now()->toIso8601String(), 'weeks' => 4]);
        }],

        'finds the default-branch CI failures that qualify, one for each job, newest first' => [function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
            $failure = fn (string $job, int $hoursAgo, array $more = []) => CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'main', 'job_name' => $job, 'workflow_path' => '.github/workflows/ci.yml', 'failed_step' => null, 'failed_at' => now()->subHours($hoursAgo), ...$more]);
            $failure('Lint', 5, ['job_url' => 'https://ci.test/old']);
            $lint = $failure('Lint', 1, ['job_url' => 'https://ci.test/new', 'head_sha' => 'headsha']);
            $failure('Types', 2);
            $failure('Build', 3);
            $failure('Other', 0, ['branch' => 'feature/x']);
            $failure('Resolved', 0, ['resolved_at' => now(), 'resolution' => 'green']);
            CiFailureClaim::factory()->create(['repo' => 'acme/widgets', 'fix_merge_sha' => 'fixsha', 'yak_task_id' => null, 'created_at' => now()]);

            $qualifier = Mockery::mock(CiFailureQualifier::class);
            $qualifier->shouldReceive('qualify')->andReturnUsing(fn (Repository $repo, CiJobFailure $row) => new CiFailureQualification($row->job_name !== 'Build', 'default_branch', collect([$row])));
            $creator = Mockery::mock(CiFailureTaskCreator::class);
            $creator->shouldReceive('gather')->andReturn(['excerpts' => [7 => 'boom'], 'author' => 'octocat']);
            $github = Mockery::mock(AppService::class);
            $github->shouldReceive('isAncestor')->with(Mockery::any(), 'acme/widgets', 'fixsha', Mockery::any())->andReturn(true);
            $step = new CiFailuresStep($qualifier, $creator, $github);

            $items = $step->items($repository, [], false, fn () => null);

            expect(builtInsAreaKeys($items))->toBe(['ci-failure:acme/widgets:.github/workflows/ci.yml:Lint', 'ci-failure:acme/widgets:.github/workflows/ci.yml:Types'])
                ->and($items[0])->title->toBe('Lint is failing on main')->url->toBe('https://ci.test/new')
                ->and($items[0]->facts)->toMatchArray(['job_name' => 'Lint', 'head_sha' => $lint->head_sha, 'excerpts' => [7 => 'boom'], 'author' => 'octocat', 'contains_fix' => ['fixsha' => true]])
                ->not->toHaveKey('failed_step')
                ->and($step->items($repository, ['limit' => 1], false, fn () => null))->toHaveCount(1);
        }],

        'finds the previews of the repository that failed lately and were not investigated at their commit' => [function (): void {
            $repository = Repository::factory()->create(['deployments_enabled' => true]);
            $deployment = function (string $sha, int $minutesAgo, array $more = []) use ($repository): BranchDeployment {
                $row = BranchDeployment::factory()->for($repository)->failed('deploy: boom')->create(['current_commit_sha' => $sha, 'status' => DeploymentStatus::Failed, 'branch_name' => "branch-{$sha}", ...$more]);
                $row->forceFill(['updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

                return $row;
            };
            $newest = $deployment('aaa', 1);
            $investigated = $deployment('bbb', 2);
            $atTheEdge = $deployment('ccc', 24 * 60);
            $deployment('ddd', 24 * 60 + 1);
            $deployment('eee', 1, ['status' => DeploymentStatus::Pending]);
            $deployment('fff', 1, ['repository_id' => Repository::factory()->create()->id]);
            $repair = PreviewRepair::factory()->create(['repository_id' => $repository->id]);
            DB::table('preview_repair_deployments')->insert(['preview_repair_id' => $repair->id, 'branch_deployment_id' => $investigated->id, 'head_sha' => 'bbb', 'failed_at' => now()]);
            $step = app(PreviewFailedStep::class);

            $items = $step->items($repository, ['limit' => 5], false, fn () => null);

            expect(builtInsAreaKeys($items))->toBe(["preview-failed:{$newest->id}", "preview-failed:{$atTheEdge->id}"])
                ->and($items[0])->title->toBe('The preview for branch-aaa failed')->url->toBe(route('deployments.show', $newest))
                ->facts->toMatchArray(['deployment_id' => $newest->id, 'branch_name' => 'branch-aaa', 'head_sha' => 'aaa'])
                ->and($step->items($repository, ['limit' => 1], false, fn () => null))->toHaveCount(1)
                ->and(PreviewFailedStep::wasInvestigated($investigated, 'other'))->toBeFalse()
                ->and(PreviewFailedStep::wasInvestigated($investigated, null))->toBeFalse();
        }],

        'has an item when the number of a connection is past a limit' => [function (array $limits, string $answer, bool $isError, ?float $reading, array $sentences): void {
            $connection = Connection::factory()->create(['name' => 'Analytics', 'tools' => [['name' => 'report', 'annotations' => ['readOnlyHint' => true]]]]);
            $person = User::factory()->create();
            $caller = Mockery::mock(ConnectionCaller::class);
            $caller->shouldReceive('call')->once()->withArgs(fn (Connection $called, ?User $as, string $tool): bool => $called->is($connection) && $as?->is($person) && $tool === 'report')->andReturn(new ConnectionAnswer($answer, $isError));
            $this->app->instance(ConnectionCaller::class, $caller);
            $said = [];

            $items = app(ConnectionCheckStep::class)->items(new Repository, ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => $person->id, ...$limits], false, builtInsAreaSay($said));

            expect($said)->toBe($sentences)->and($items)->toHaveCount($reading === null ? 0 : 1);

            if ($reading !== null) {
                expect($items[0])->key->toBe("connection-check:{$connection->id}:report")->title->toBe("Analytics reads {$reading}")
                    ->facts->toBe(['connection' => 'Analytics', 'tool' => 'report', 'reading' => $reading]);
            }
        }, [
            'above the limit' => [['above' => 100], '{"total": 120}', false, 120.0, []],
            'at the upper limit' => [['above' => 120], '{"total": 120}', false, null, []],
            'below the limit' => [['below' => 121], '{"total": 120}', false, 120.0, []],
            'at the lower limit' => [['below' => 120], '{"total": 120}', false, null, []],
            'no limit' => [[], '{"total": 120}', false, 120.0, []],
            'an error' => [[], 'down', true, null, ['Analytics did not answer.']],
            'no number' => [[], '{"total": "many"}', false, null, ['Could not read a number from the check.']],
        ]],

        'never calls a tool that can change something, nor a connection the person may not use' => [function (array $tools, string $access, string $sentence): void {
            $connection = Connection::factory()->create(['name' => 'Analytics', 'access' => $access, 'tools' => $tools]);
            $caller = Mockery::mock(ConnectionCaller::class);
            $caller->shouldNotReceive('call');
            $this->app->instance(ConnectionCaller::class, $caller);
            $said = [];

            $items = app(ConnectionCheckStep::class)->items(new Repository, ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => User::factory()->create()->id], false, builtInsAreaSay($said));

            expect($items)->toBe([])->and($said)->toBe([$sentence]);
        }, [
            'a write tool' => [[['name' => 'report']], 'everyone', 'The check may only read, and report can change something.'],
            'a connection for others' => [[['name' => 'report', 'annotations' => ['readOnlyHint' => true]]], 'chosen', 'Analytics is not available to the person this automation acts for.'],
        ]],

        'says when the check has nothing to read' => [function (): void {
            $said = [];

            expect(app(ConnectionCheckStep::class)->items(new Repository, [], false, builtInsAreaSay($said)))->toBe([])
                ->and($said)->toBe(['The check has no connection, tool or path to read.']);
        }],
    ]);
});
