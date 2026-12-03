<?php

use App\DataTransferObjects\PullRequestRiskReport;
use App\Models\Repository;
use App\Services\PullRequestDescription\RiskReporter;
use App\Services\RiskProfileMatcher;
use App\Services\RiskProfileVerdict;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);
});

function profileWithAreas(): void
{
    fakeYakFiles(['risk-profile.yml' => <<<'YAML'
version: 1
areas:
  - name: Payment path
    risk: high
    paths: ["app/Services/OrderService.php"]
    symbols: []
    rationale: Takes payments.
    evidence: ["OrderService"]
  - name: Docs
    risk: low
    paths: ["docs/**"]
    symbols: []
    rationale: Prose.
    evidence: ["docs"]
unknowns: []
YAML]);
}

function reportFor(array $files): PullRequestRiskReport
{
    return app(RiskReporter::class)->report(Repository::factory()->create(), $files);
}

it('reports a high area with its files and lines', function () {
    profileWithAreas();

    $report = reportFor([
        ['filename' => 'app/Services/OrderService.php', 'additions' => 7, 'deletions' => 3],
        ['filename' => 'docs/a.md', 'additions' => 1, 'deletions' => 1],
        ['filename' => 'app/Other.php', 'additions' => 4, 'deletions' => 0],
    ]);

    expect($report->status)->toBe('profiled')->and($report->level)->toBe('high')->and($report->fileCount)->toBe(3)
        ->and($report->attentionAreas)->toHaveCount(1)
        ->and($report->attentionAreas[0])->toBe(['name' => 'Payment path', 'level' => 'high', 'additions' => 7, 'deletions' => 3, 'files' => ['app/Services/OrderService.php']])
        ->and($report->attentionFiles())->toBe(['app/Services/OrderService.php'])
        ->and(array_column($report->levels, 'level'))->toBe(['critical', 'high', 'unknown', 'medium', 'low', 'none'])
        ->and($report->levels[1])->toBe(['level' => 'high', 'files' => 1, 'lines' => 10])
        ->and($report->levels[4])->toBe(['level' => 'low', 'files' => 1, 'lines' => 2])
        ->and($report->levels[5])->toBe(['level' => 'none', 'files' => 1, 'lines' => 4])
        ->and($report->levels[0])->toBe(['level' => 'critical', 'files' => 0, 'lines' => 0]);
});

it('puts a floor file in a Protected files area at high', function () {
    profileWithAreas();

    $report = reportFor([['filename' => '.yak/config.yml', 'additions' => 2, 'deletions' => 1]]);

    expect($report->level)->toBe('high')
        ->and($report->attentionAreas[0])->toMatchArray(['name' => 'Protected files', 'level' => 'high', 'files' => ['.yak/config.yml']]);
});

it('puts an unchecked file in a Could not classify area at high', function () {
    profileWithAreas();
    $matcher = Mockery::mock(RiskProfileMatcher::class);
    $matcher->shouldReceive('classify')->andReturn(['isCapped' => false, 'files' => ['x/y.php' => ['area' => null, 'isFloor' => false, 'isUnchecked' => true, 'owners' => []]]]);
    app()->instance(RiskProfileMatcher::class, $matcher);

    $report = reportFor([['filename' => 'x/y.php', 'additions' => 1, 'deletions' => 0]]);

    expect($report->attentionAreas[0])->toMatchArray(['name' => 'Could not classify', 'level' => 'high', 'files' => ['x/y.php']]);
});

it('leaves the level null when no file is in an area', function () {
    profileWithAreas();

    $report = reportFor([['filename' => 'app/Other.php', 'additions' => 4, 'deletions' => 0]]);

    expect($report->status)->toBe('profiled')->and($report->level)->toBeNull()->and($report->attentionAreas)->toBe([])
        ->and($report->levels[5]['files'])->toBe(1);
});

it('reports a low level when only low areas match', function () {
    profileWithAreas();

    expect(reportFor([['filename' => 'docs/a.md', 'additions' => 1, 'deletions' => 0]])->level)->toBe('low');
});

it('reports no-profile without a profile', function () {
    fakeYakFiles(['config.yml' => "version: 1\n"]);

    $report = reportFor([['filename' => 'a.php', 'additions' => 1, 'deletions' => 0]]);

    expect($report->status)->toBe('no-profile')->and($report->level)->toBeNull()->and($report->fileCount)->toBe(1)
        ->and($report->levels)->toBe([])->and($report->attentionAreas)->toBe([]);
});

it('reports too-large for 201 files', function () {
    profileWithAreas();
    $files = array_map(fn (int $number): array => ['filename' => "f{$number}.php", 'additions' => 1, 'deletions' => 0], range(1, 201));

    $report = reportFor($files);

    expect($report->status)->toBe('too-large')->and($report->fileCount)->toBe(201)->and($report->level)->toBeNull();
});

it('reports failed when evaluation throws', function () {
    profileWithAreas();
    $verdict = Mockery::mock(RiskProfileVerdict::class);
    $verdict->shouldReceive('evaluate')->andThrow(new RuntimeException('boom'));
    app()->instance(RiskProfileVerdict::class, $verdict);

    $report = reportFor([['filename' => 'a.php', 'additions' => 1, 'deletions' => 0]]);

    expect($report->status)->toBe('failed')->and($report->fileCount)->toBe(1)->and($report->attentionAreas)->toBe([]);
});
