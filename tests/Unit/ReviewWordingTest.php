<?php

use App\Support\ReviewWording;

it('builds the verdict sentence for each combination', function (int $blocking, int $shouldFix, int $questions, int $nits, bool $hasInlineComments, string $expected) {
    expect(ReviewWording::verdict($blocking, $shouldFix, $questions, $nits, $hasInlineComments))->toBe($expected);
})->with([
    'nothing' => [0, 0, 0, 0, false, 'LGTM'],
    'nothing, inline' => [0, 0, 0, 0, true, 'LGTM'],
    'one nit, inline' => [0, 0, 0, 1, true, '**LGTM.** 1 nit, inline below.'],
    'nits, not inline' => [0, 0, 0, 3, false, '**LGTM.** 3 nits.'],
    'one blocking, inline' => [1, 0, 0, 0, true, '**1 problem blocks this merge.** The details are inline below, and each proven one shows how it was checked.'],
    'two blocking' => [2, 0, 0, 0, false, '**2 problems block this merge.**'],
    'blocking and should fix' => [1, 2, 0, 0, false, '**1 problem blocks this merge.** 2 more should be fixed.'],
    'one more should be fixed' => [3, 1, 0, 0, false, '**3 problems block this merge.** 1 more should be fixed.'],
    'blocking, should fix and a question' => [1, 1, 1, 0, true, '**1 problem blocks this merge.** 1 more should be fixed, and 1 question needs an answer from a person. The details are inline below, and each proven one shows how it was checked.'],
    'two questions' => [1, 2, 2, 0, true, '**1 problem blocks this merge.** 2 more should be fixed, and 2 questions need an answer from a person. The details are inline below, and each proven one shows how it was checked.'],
    'blocking and questions' => [1, 0, 2, 0, false, '**1 problem blocks this merge.** 2 questions need an answer from a person.'],
    'nothing blocks, one thing, inline' => [0, 1, 0, 0, true, '**Nothing blocks this merge.** 1 thing should be fixed. The details are inline below, and each proven one shows how it was checked.'],
    'nothing blocks, things and nits' => [0, 6, 0, 5, true, '**Nothing blocks this merge.** 6 things should be fixed. There are also 5 nits. The details are inline below, and each proven one shows how it was checked.'],
    'one nit besides a problem' => [1, 0, 0, 1, false, '**1 problem blocks this merge.** There is also 1 nit.'],
    'things and questions' => [0, 3, 2, 0, false, '**Nothing blocks this merge.** 3 things should be fixed, and 2 questions need an answer from a person.'],
    'no problems but questions, inline' => [0, 0, 2, 0, true, '**No problems found.** 2 questions need an answer from a person. The details are inline below, and each proven one shows how it was checked.'],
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

it('titles a completed check by what is left to do', function (int $blocking, int $shouldFix, int $questions, int $nits, string $title, string $conclusion) {
    expect(ReviewWording::checkTitle($blocking, $shouldFix, $questions, $nits))->toBe($title)
        ->and(ReviewWording::checkConclusion($blocking, $shouldFix, $questions))->toBe($conclusion);
})->with([
    'everything' => [1, 2, 2, 0, 'Done · 1 blocks merge, 2 should fix, 2 questions', 'neutral'],
    'several blocking' => [3, 0, 0, 0, 'Done · 3 block merge', 'neutral'],
    'one question' => [0, 0, 1, 0, 'Done · 1 question', 'neutral'],
    'should fix only' => [0, 4, 0, 0, 'Done · 4 should fix', 'neutral'],
    'should fix and nits' => [0, 6, 0, 5, 'Done · 6 should fix, 5 nits', 'neutral'],
    'only nits' => [0, 0, 0, 3, 'Done · 3 nits', 'success'],
    'one nit' => [0, 0, 0, 1, 'Done · 1 nit', 'success'],
    'nothing' => [0, 0, 0, 0, 'Done · no problems found', 'success'],
]);

it('words the lead sentence of a verdict without marks', function (int $blocking, int $shouldFix, string $expected) {
    expect(ReviewWording::plainVerdict($blocking, $shouldFix))->toBe($expected);
})->with([
    'one blocking' => [1, 0, '1 problem blocks this merge'],
    'two blocking' => [2, 3, '2 problems block this merge'],
    'should fix only' => [0, 2, 'Nothing blocks this merge'],
    'nothing' => [0, 0, 'LGTM'],
]);

it('does not say LGTM while a question is open', function () {
    expect(ReviewWording::plainVerdict(0, 0, 1))->toBe('No problems found')
        ->and(ReviewWording::verdict(0, 0, 1, 0, false))->toStartWith('**No problems found.** 1 question');
});

it('words the verdict without its lead sentence', function (int $blocking, int $shouldFix, int $questions, int $nits, bool $hasInlineComments, string $expected) {
    expect(ReviewWording::restSentence($blocking, $shouldFix, $questions, $nits, $hasInlineComments))->toBe($expected);
})->with([
    'blocking with should fix, questions and nits' => [1, 3, 2, 4, true, '3 more things should be fixed, and 2 questions need an answer from a person. There are also 4 nits. The details are inline below, and each proven one shows how it was checked.'],
    'one more thing' => [2, 1, 0, 0, false, '1 more thing should be fixed.'],
    'should fix only' => [0, 2, 0, 0, false, '2 things should be fixed.'],
    'nits only' => [0, 0, 0, 3, true, '3 nits, inline below.'],
    'clean' => [0, 0, 0, 0, true, ''],
    'blocking alone' => [1, 0, 0, 0, false, ''],
]);

it('builds the verdict from the plain verdict and the rest sentence', function () {
    foreach ([0, 1, 2] as $blocking) {
        foreach ([0, 1, 3] as $shouldFix) {
            foreach ([0, 1, 2] as $questions) {
                foreach ([0, 1, 4] as $nits) {
                    foreach ([false, true] as $inline) {
                        $lead = '**' . ReviewWording::plainVerdict($blocking, $shouldFix, $questions) . '.**';
                        $rest = ReviewWording::restSentence($blocking, $shouldFix, $questions, $nits, $inline);
                        // The rest sentence rewords "N more should be fixed" and capitalises its first letter.
                        $restAsVerdict = lcfirst((string) preg_replace('/(\d+) more things? should be fixed/', '$1 more should be fixed', $rest));
                        // A review with nothing to say is the bare word, without bold or a full stop.
                        $lead = $lead === '**LGTM.**' && $rest === '' ? 'LGTM' : $lead;
                        $expected = $rest === '' ? $lead : $lead . ' ' . $restAsVerdict;
                        $actual = ReviewWording::verdict($blocking, $shouldFix, $questions, $nits, $inline);

                        // lcfirst only changes a letter; digits and "There"/"The" differ, so compare case-insensitively on the first letter.
                        expect(mb_strtolower($actual))->toBe(mb_strtolower($expected));
                        expect(str_starts_with($actual, $lead))->toBeTrue();
                    }
                }
            }
        }
    }
});
