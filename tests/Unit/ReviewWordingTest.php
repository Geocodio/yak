<?php

use App\Support\ReviewWording;

it('builds the verdict sentence for each combination', function (int $blocking, int $shouldFix, int $questions, bool $hasInlineComments, string $expected) {
    expect(ReviewWording::verdict($blocking, $shouldFix, $questions, $hasInlineComments))->toBe($expected);
})->with([
    'one blocking, inline' => [1, 0, 0, true, '**1 problem blocks this merge.** All are inline below, and each proven one shows how it was checked.'],
    'two blocking' => [2, 0, 0, false, '**2 problems block this merge.**'],
    'blocking and should fix' => [1, 2, 0, false, '**1 problem blocks this merge.** 2 more should be fixed.'],
    'one more should be fixed' => [3, 1, 0, false, '**3 problems block this merge.** 1 more should be fixed.'],
    'blocking, should fix and a question' => [1, 1, 1, true, '**1 problem blocks this merge.** 1 more should be fixed and 1 question needs an answer from a person. All are inline below, and each proven one shows how it was checked.'],
    'blocking and questions' => [1, 0, 2, false, '**1 problem blocks this merge.** 2 questions need an answer from a person.'],
    'nothing blocks, one thing' => [0, 1, 0, false, '**Nothing blocks this merge.** 1 thing should be fixed.'],
    'nothing blocks, things and questions' => [0, 3, 2, false, '**Nothing blocks this merge.** 3 things should be fixed and 2 questions need an answer from a person.'],
    'no problems' => [0, 0, 0, false, '**No problems found.**'],
    'no problems but questions, inline' => [0, 0, 2, true, '**No problems found.** 2 questions need an answer from a person. All are inline below, and each proven one shows how it was checked.'],
]);

it('has a lead for each severity and for a question', function () {
    expect(ReviewWording::lead('must_fix'))->toBe('**Blocks merge.**')
        ->and(ReviewWording::lead('should_fix'))->toBe('**Should fix.**')
        ->and(ReviewWording::lead('consider'))->toBe('**Nit.**')
        ->and(ReviewWording::QUESTION_LEAD)->toBe('**Question.**');
});

it('joins names with commas and a final and', function () {
    expect(ReviewWording::joinNames([]))->toBe('')
        ->and(ReviewWording::joinNames(['logic']))->toBe('logic')
        ->and(ReviewWording::joinNames(['logic (3 of 3 runs)', 'security']))->toBe('logic (3 of 3 runs) and security')
        ->and(ReviewWording::joinNames(['a', 'b', 'c']))->toBe('a, b and c');
});

it('builds the footer line, with or without the specialists', function () {
    expect(ReviewWording::footer('Correctness'))->toBe('<sub>Correctness</sub>')
        ->and(ReviewWording::footer('Correctness', 'logic (3 of 3 runs) and security'))->toBe('<sub>Correctness · found by logic (3 of 3 runs) and security</sub>');
});

it('drops a leading nit prefix from a consider comment and capitalises the rest', function (string $text, string $expected) {
    expect(ReviewWording::withoutNitPrefix($text))->toBe($expected);
})->with([
    'lowercase prefix' => ['nit: rename this variable', 'Rename this variable'],
    'any case' => ['Nit:   use a constant', 'Use a constant'],
    'no prefix' => ['rename this variable', 'rename this variable'],
    'the word inside' => ['This is a nit: not a prefix', 'This is a nit: not a prefix'],
]);

it('titles a completed check by what is left to do', function (int $blocking, int $shouldFix, int $questions, string $title, string $conclusion) {
    expect(ReviewWording::checkTitle($blocking, $shouldFix, $questions))->toBe($title)
        ->and(ReviewWording::checkConclusion($blocking, $shouldFix, $questions))->toBe($conclusion);
})->with([
    'everything' => [1, 2, 2, 'Done · 1 blocks merge, 2 should fix, 2 questions', 'neutral'],
    'several blocking' => [3, 0, 0, 'Done · 3 block merge', 'neutral'],
    'one question' => [0, 0, 1, 'Done · 1 question', 'neutral'],
    'should fix only' => [0, 4, 0, 'Done · 4 should fix', 'neutral'],
    'nothing' => [0, 0, 0, 'Done · no problems found', 'success'],
]);
