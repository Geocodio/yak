<?php

use App\DataTransferObjects\ConcernCheckResult;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Models\Repository;
use App\Services\ConcernCheck;
use App\Services\PullRequestDescription\RiskReporter;

const REVIEWS_G2_CONCERNS = "version: 2\nconcerns:\n"
    . "  - name: Billing\n    approval: always_human\n    description: Money.\n"
    . "  - name: Public API responses\n    approval: when_tested\n    description: Payloads.\n"
    . "  - name: Authentication\n    approval: always_human\n    description: Sign in.\n";

/** Reports on `$fileCount` files with a ConcernCheck that answers `$result`; `$calls` counts how often it was asked. */
function reviewsG2Report(?ConcernCheckResult $result = null, int $fileCount = 1, ?string $profile = REVIEWS_G2_CONCERNS, int &$calls = 0): PullRequestRiskReport
{
    fakeYakFiles($profile === null ? [] : ['risk-profile.yml' => $profile]);
    $check = mock(ConcernCheck::class);
    $check->shouldReceive('check')->andReturnUsing(function () use ($result, &$calls) {
        $calls++;

        return $result ?? ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'should not run');
    });
    app()->instance(ConcernCheck::class, $check);

    return app(RiskReporter::class)->report(Repository::factory()->create(), array_fill(0, $fileCount, ['filename' => 'a.php', 'patch' => '@@']));
}

it('answers without the classifier when there are no concerns, or too many files for it', function () {
    $calls = 0;

    expect(reviewsG2Report(profile: null, calls: $calls))->status->toBe('no-concerns')->level->toBeNull();

    foreach ([1, 201] as $files) {
        expect(reviewsG2Report(fileCount: $files, profile: "version: 2\nconcerns: []\n", calls: $calls))->status->toBe('clear')->level->toBe('low')->concernCount->toBe(0);
    }

    expect(reviewsG2Report(fileCount: 201, calls: $calls))->status->toBe('too-large')->level->toBeNull()->fileCount->toBe(201)
        ->and($calls)->toBe(0);
});

it('judges the level from what the check says', function () {
    $cases = [
        'clear' => [new ConcernCheckResult([], 'no_runtime_change', false), 'clear', 'low', 200],
        'unsure' => [new ConcernCheckResult([], 'behavior_change', true), 'unsure', 'high', 1],
        'failed' => [ConcernCheckResult::failed(ConcernCheckFailure::NoFiles, 'No changed files to classify.'), 'failed', null, 1],
        'only when tested' => [new ConcernCheckResult([['name' => 'Public API responses', 'evidence' => 'Adds a field.']], 'behavior_change', false), 'touched', 'medium', 1],
    ];

    foreach ($cases as [$result, $status, $level, $fileCount]) {
        $report = reviewsG2Report($result, $fileCount);

        expect($report)->status->toBe($status)->level->toBe($level)->fileCount->toBe($fileCount);
    }
});

it('lists what is touched with its approval and evidence, high for an always-human one', function () {
    $report = reviewsG2Report(new ConcernCheckResult([['name' => 'Billing', 'evidence' => 'Changes overage charges.'], ['name' => 'Public API responses', 'evidence' => 'Adds a field.']], 'behavior_change', false));

    expect($report)->level->toBe('high')->concernCount->toBe(3)->touched->toBe([
        ['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes overage charges.'],
        ['name' => 'Public API responses', 'approval' => 'when_tested', 'evidence' => 'Adds a field.'],
    ])
        ->and(reviewsG2Report(ConcernCheckResult::failed(ConcernCheckFailure::NoFiles, 'x'))->failure)->toBe(ConcernCheckFailure::NoFiles);
});
