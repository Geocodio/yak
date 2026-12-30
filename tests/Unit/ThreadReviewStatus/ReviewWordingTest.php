<?php

use App\Http\Resources\ThreadReviewsData;

it('words the verdict as people read it, and says approved only when Yak approved on GitHub', function (string $verdict, ?string $event, string $label): void {
    expect(ThreadReviewsData::verdictLabel($verdict, ['risk' => 'low', 'event' => $event]))->toBe($label);
})->with([
    'approve, commented' => ['Approve', 'COMMENT', 'Looks good'],
    'suggestions, commented' => ['Approve with suggestions', 'COMMENT', 'Looks good, with suggestions'],
    'changes, commented' => ['Request changes', 'COMMENT', 'Changes needed'],
    'approve, approved on GitHub' => ['Approve', 'APPROVE', 'Approved'],
    'changes, requested on GitHub' => ['Request changes', 'REQUEST_CHANGES', 'Changes requested'],
    'approve, before events were stored' => ['Approve', null, 'Looks good'],
]);

it('tones the review chip by the verdict and the open findings', function (string $verdict, int $mustFix, int $shouldFix, string $tone): void {
    $row = ['state' => 'reviewed', 'round' => 1, 'verdict' => $verdict, 'failure' => null, 'counts' => ['mustFix' => $mustFix, 'shouldFix' => $shouldFix, 'questions' => 0, 'nits' => 1]];

    expect(ThreadReviewsData::glyph($row))->toBe(['tone' => $tone, 'mustFix' => $mustFix, 'activity' => null]);
})->with([
    'must-fix' => ['Approve', 1, 0, 'fail'],
    'requested changes' => ['Request changes', 0, 0, 'fail'],
    'should-fix' => ['Approve', 0, 1, 'warn'],
    'suggestions' => ['Approve with suggestions', 0, 0, 'warn'],
    'clean' => ['Approve', 0, 0, 'ok'],
]);
