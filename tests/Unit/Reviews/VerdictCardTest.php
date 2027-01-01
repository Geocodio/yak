<?php

use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Support\ReviewWording;

/**
 * The stored state of a review, as far as the verdict card reads it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reviewsG4CardState(array $overrides = []): array
{
    return array_replace([
        'counts' => ['blocking' => 1, 'should_fix' => 1, 'questions' => 0, 'nits' => 0],
        'details' => ['proof' => null, 'earlier' => null, 'checked_by' => null],
        'commit' => 'a1b2c3d4e5f6a7b8',
    ], $overrides);
}

it('draws the card from the counts the verdict used', function (array $counts, string $verdict, string $headline, array $labels) {
    $props = ReviewBodyComposer::cardProps(reviewsG4CardState(['counts' => $counts]));

    expect($props['verdict'])->toBe($verdict)
        ->and($props['headline'])->toBe($headline)
        ->and($props['headline'])->toBe(ReviewWording::plainVerdict($counts['blocking'], $counts['should_fix'], $counts['questions']))
        ->and(array_column($props['counts'], 'label'))->toBe($labels)
        ->and($props['commit'])->toBe('a1b2c3d');
})->with([
    'one blocking' => [['blocking' => 1, 'should_fix' => 2, 'questions' => 1, 'nits' => 2], 'blocks', '1 problem blocks this merge', ['1 blocks merge', '2 should fix', '2 nits', '1 question']],
    'two blocking' => [['blocking' => 2, 'should_fix' => 0, 'questions' => 2, 'nits' => 1], 'blocks', '2 problems block this merge', ['2 block merge', '1 nit', '2 questions']],
    'should fix only' => [['blocking' => 0, 'should_fix' => 1, 'questions' => 0, 'nits' => 0], 'should_fix', 'Nothing blocks this merge', ['1 should fix']],
    'nits only' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 3], 'clean', 'LGTM', ['3 nits']],
    'questions only' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 1, 'nits' => 0], 'clean', 'No problems found', ['1 question']],
    'clean' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0], 'clean', 'LGTM', []],
]);

it('lists the detail lines that apply, in order', function () {
    $props = ReviewBodyComposer::cardProps(reviewsG4CardState(['details' => ['proof' => '1 traced', 'earlier' => null, 'checked_by' => 'logic and security']]));
    $all = ReviewBodyComposer::cardProps(reviewsG4CardState(['details' => ['proof' => '2 reproduced by running code', 'earlier' => '1 finding fixed', 'checked_by' => 'logic']]));

    expect($props['details'])->toBe([['label' => 'Proof', 'value' => '1 traced'], ['label' => 'Checked by', 'value' => 'logic and security']])
        ->and(array_column($all['details'], 'label'))->toBe(['Proof', 'Earlier', 'Checked by'])
        ->and(ReviewBodyComposer::cardProps(reviewsG4CardState())['details'])->toBe([]);
});

it('writes the alt text of a clean card without counts', function () {
    expect(ReviewBodyComposer::cardAlt(reviewsG4CardState(['counts' => ['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]])))
        ->toBe('LGTM. Commit a1b2c3d.');
});

it('names on the card the same counts as the check title, under the verdict headline', function (int $blocking, int $shouldFix, int $questions, int $nits) {
    $props = ReviewBodyComposer::cardProps(reviewsG4CardState(['counts' => ['blocking' => $blocking, 'should_fix' => $shouldFix, 'questions' => $questions, 'nits' => $nits]]));
    $title = ReviewWording::checkTitle($blocking, $shouldFix, $questions, $nits);
    $titleCounts = $title === 'Done · no problems found' ? [] : explode(', ', substr($title, strlen('Done · ')));
    $cardCounts = array_column($props['counts'], 'label');
    sort($titleCounts);
    sort($cardCounts);

    expect($cardCounts)->toBe($titleCounts)
        ->and($props['headline'])->toBe(ReviewWording::plainVerdict($blocking, $shouldFix, $questions))
        ->and(ReviewWording::verdict($blocking, $shouldFix, $questions, $nits, true))->toStartWith($title === 'Done · no problems found' ? 'LGTM' : '**' . $props['headline'] . '.**');
})->with([
    'clean' => [0, 0, 0, 0],
    'one of each' => [1, 1, 1, 1],
    'plural' => [2, 3, 2, 4],
    'blocking only' => [1, 0, 0, 0],
    'should fix only' => [0, 2, 0, 0],
    'questions only' => [0, 0, 3, 0],
    'nits only' => [0, 0, 0, 1],
    'blocking and nits' => [3, 0, 0, 2],
]);
