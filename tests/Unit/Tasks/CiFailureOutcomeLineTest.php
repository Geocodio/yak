<?php

use App\Services\CiFailure\CiFailureOutcome;

it('reads the outcome line of a summary', function (?string $summary, CiFailureOutcome $expected): void {
    expect(CiFailureOutcome::fromSummary($summary))->toBe($expected);
})->with([
    'fixed' => ["Done.\n\nCI-FAILURE-OUTCOME: fixed", CiFailureOutcome::Fixed],
    'unverified' => ["Done.\n\nCI-FAILURE-OUTCOME: unverified_fix", CiFailureOutcome::UnverifiedFix],
    'already fixed' => ["Done.\n\nCI-FAILURE-OUTCOME: already_fixed", CiFailureOutcome::AlreadyFixed],
    'not shared' => ["Done.\n\nCI-FAILURE-OUTCOME: not_shared", CiFailureOutcome::NotShared],
    'covered' => ["Done.\n\nCI-FAILURE-OUTCOME: covered_by_pr #12", CiFailureOutcome::CoveredByPullRequest],
    'cannot fix' => ["Done.\n\nCI-FAILURE-OUTCOME: cannot_fix", CiFailureOutcome::CannotFix],
    'trailing whitespace' => ["Done.\n\nCI-FAILURE-OUTCOME: fixed  \t", CiFailureOutcome::Fixed],
    'windows line ends' => ["Done.\r\n\r\nCI-FAILURE-OUTCOME: unverified_fix\r\n", CiFailureOutcome::UnverifiedFix],
    'bold line' => ["Done.\n\n**CI-FAILURE-OUTCOME: already_fixed**", CiFailureOutcome::AlreadyFixed],
    'bold label' => ["Done.\n\n**CI-FAILURE-OUTCOME:** not_shared", CiFailureOutcome::NotShared],
    'backticks' => ["Done.\n\n`CI-FAILURE-OUTCOME: covered_by_pr #4`", CiFailureOutcome::CoveredByPullRequest],
    'the last line wins over a quoted example' => ["CI-FAILURE-OUTCOME: fixed\nthen\nCI-FAILURE-OUTCOME: not_shared", CiFailureOutcome::NotShared],
    'no summary' => [null, CiFailureOutcome::CannotFix],
    'no line' => ['all done', CiFailureOutcome::CannotFix],
    'covered without a number' => ['CI-FAILURE-OUTCOME: covered_by_pr', CiFailureOutcome::CannotFix],
    'unknown word' => ['CI-FAILURE-OUTCOME: maybe', CiFailureOutcome::CannotFix],
    'quoted mid line' => ['Quoted CI-FAILURE-OUTCOME: fixed', CiFailureOutcome::CannotFix],
]);

it('takes the outcome lines out of a summary and reads the covering pull request number', function (): void {
    expect(CiFailureOutcome::withoutLine("Fixed the lockfile.\n\n**CI-FAILURE-OUTCOME: fixed**\n"))->toBe('Fixed the lockfile.')
        ->and(CiFailureOutcome::withoutLine("Quoted CI-FAILURE-OUTCOME: fixed mid-line stays.\nCI-FAILURE-OUTCOME: cannot_fix"))->toBe('Quoted CI-FAILURE-OUTCOME: fixed mid-line stays.')
        ->and(CiFailureOutcome::withoutLine(null))->toBeNull()
        ->and(CiFailureOutcome::hasLine('all done'))->toBeFalse()
        ->and(CiFailureOutcome::hasLine('CI-FAILURE-OUTCOME: cannot_fix'))->toBeTrue()
        ->and(CiFailureOutcome::coveredPullRequestNumber('CI-FAILURE-OUTCOME: covered_by_pr #77'))->toBe(77)
        ->and(CiFailureOutcome::coveredPullRequestNumber('CI-FAILURE-OUTCOME: fixed'))->toBeNull();
});
