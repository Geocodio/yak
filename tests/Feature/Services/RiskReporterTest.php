<?php

use App\DataTransferObjects\ConcernCheckResult;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Models\Repository;
use App\Services\ConcernCheck;
use App\Services\PullRequestDescription\RiskReporter;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);
});

function concernsFile(int $count = 3): void
{
    $concerns = [
        ['Billing', 'always_human'],
        ['Public API responses', 'when_tested'],
        ['Authentication', 'always_human'],
    ];

    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns:\n" . implode('', array_map(
        fn (array $concern): string => "  - name: {$concern[0]}\n    approval: {$concern[1]}\n    description: Something about it.\n",
        array_slice($concerns, 0, $count),
    ))]);
}

/** Binds a ConcernCheck that answers with `$result` and counts its calls in `$calls`. */
function fakeConcernCheck(ConcernCheckResult $result, ?ArrayObject $calls = null): void
{
    app()->instance(ConcernCheck::class, new class($result, $calls ?? new ArrayObject) extends ConcernCheck
    {
        public function __construct(private ConcernCheckResult $result, private ArrayObject $calls) {}

        public function check(array $concerns, array $files): ConcernCheckResult
        {
            $this->calls[] = $files;

            return $this->result;
        }
    });
}

function reportFor(array $files = [['filename' => 'a.php', 'patch' => '@@']]): PullRequestRiskReport
{
    return app(RiskReporter::class)->report(Repository::factory()->create(), $files);
}

it('reports no-concerns without a concerns file', function () {
    fakeYakFiles([]);

    $report = reportFor();

    expect($report->status)->toBe('no-concerns')->and($report->level)->toBeNull();
});

it('reports clear and low for an empty concerns list without calling the classifier', function () {
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns: []\n"]);
    $calls = new ArrayObject;
    fakeConcernCheck(ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'should not run'), $calls);

    $report = reportFor();

    expect($report->status)->toBe('clear')->and($report->level)->toBe('low')->and($report->concernCount)->toBe(0)
        ->and($calls)->toHaveCount(0);
});

it('reports too-large above 200 files', function () {
    concernsFile();
    fakeConcernCheck(new ConcernCheckResult([], 'no_runtime_change', false));

    $report = reportFor(array_fill(0, 201, ['filename' => 'a.php', 'patch' => '@@']));

    expect($report->status)->toBe('too-large')->and($report->level)->toBeNull()->and($report->fileCount)->toBe(201);
});

it('reports failed with the failure code', function () {
    concernsFile();
    fakeConcernCheck(ConcernCheckResult::failed(ConcernCheckFailure::NoFiles, 'No changed files to classify.'));

    $report = reportFor([['filename' => 'logo.png']]);

    expect($report->status)->toBe('failed')->and($report->level)->toBeNull()->and($report->failure)->toBe(ConcernCheckFailure::NoFiles);
});

it('reports unsure at high when the check is uncertain', function () {
    concernsFile();
    fakeConcernCheck(new ConcernCheckResult([], 'behavior_change', true));

    $report = reportFor();

    expect($report->status)->toBe('unsure')->and($report->level)->toBe('high')->and($report->concernCount)->toBe(3);
});

it('reports high when an always-human concern is touched, listing both with evidence', function () {
    concernsFile();
    fakeConcernCheck(new ConcernCheckResult([
        ['name' => 'Billing', 'evidence' => 'Changes overage charges.'],
        ['name' => 'Public API responses', 'evidence' => 'Adds a field.'],
    ], 'behavior_change', false));

    $report = reportFor();

    expect($report->status)->toBe('touched')->and($report->level)->toBe('high')->and($report->concernCount)->toBe(3)
        ->and($report->touched)->toBe([
            ['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes overage charges.'],
            ['name' => 'Public API responses', 'approval' => 'when_tested', 'evidence' => 'Adds a field.'],
        ]);
});

it('reports medium when only when-tested concerns are touched', function () {
    concernsFile();
    fakeConcernCheck(new ConcernCheckResult([['name' => 'Public API responses', 'evidence' => 'Adds a field.']], 'behavior_change', false));

    expect(reportFor()->level)->toBe('medium');
});

it('reports clear and low when nothing is touched', function () {
    concernsFile();
    fakeConcernCheck(new ConcernCheckResult([], 'no_runtime_change', false));

    $report = reportFor();

    expect($report->status)->toBe('clear')->and($report->level)->toBe('low')->and($report->concernCount)->toBe(3)->and($report->touched)->toBe([]);
});

it('reports clear for an empty concerns list even above 200 files, without calling the classifier', function () {
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns: []\n"]);
    $calls = new ArrayObject;
    fakeConcernCheck(ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'should not run'), $calls);

    $report = reportFor(array_fill(0, 201, ['filename' => 'a.php', 'patch' => '@@']));

    expect($report->status)->toBe('clear')->and($report->level)->toBe('low')->and($calls)->toHaveCount(0);
});
