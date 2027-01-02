<?php

use App\DataTransferObjects\TaskStop;

it('reads a CI stop stored with the former wording', function (string $summary): void {
    expect(TaskStop::isCiStop($summary, null))->toBeTrue();
})->with([
    "The automated checks on Yak's change didn't report back within 60 minutes, so Yak stopped waiting.",
    "Yak's change still fails the automated checks after 3 tries.",
    'The default branch kept failing the same checks, so Yak stopped waiting after 24 hours (tests).',
]);
