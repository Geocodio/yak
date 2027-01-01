<?php

use App\Services\ClarificationAnswerSubmitter;

it('matches a reply by number, by label, or keeps it as the person\'s own answer', function (string $reply, array $choices, ?string $other): void {
    expect(ClarificationAnswerSubmitter::matchReply(sampleQuestion('scope', ['Small', 'Large']), $reply))
        ->toBe(['choices' => $choices, 'other' => $other]);
})->with([
    'number' => ['2', ['Large'], null],
    'label in any case' => [' small ', ['Small'], null],
    'own words' => [' Medium please ', [], 'Medium please'],
    'number out of range' => ['7', [], '7'],
    'zero' => ['0', [], '0'],
]);
