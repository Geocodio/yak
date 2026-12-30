<?php

use App\Jobs\Middleware\EnsureDailyBudget;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\RunYakJob;
use App\Models\YakTask;
use App\Support\ReplyTrailers;

it('runs on the yak-claude queue behind the budget and repository checks', function () {
    $job = new RunYakJob(new YakTask);

    expect($job->queue)->toBe('yak-claude')
        ->and(array_map(fn (object $middleware): string => $middleware::class, $job->middleware()))
        ->toContain(EnsureDailyBudget::class, EnsureRepoReady::class);
});

it('takes only the teleport source for a teleport task', function () {
    expect((new YakTask(['source' => 'teleport']))->isTeleport())->toBeTrue()
        ->and((new YakTask(['source' => 'slack']))->isTeleport())->toBeFalse();
});

it('accepts a nothing-to-do verdict only as the unquoted last line', function (string $reply, bool $isVerdict) {
    expect(ReplyTrailers::saysNothingToDo($reply))->toBe($isVerdict);
})->with([
    'last line' => ["Already fixed.\n\nYak-Outcome: nothing_to_do", true],
    'only mentioned in a sentence' => ['I did not write Yak-Outcome: nothing_to_do because a person has to look.', false],
    'quoted from an alert' => ["The alert says:\n\n> Yak-Outcome: nothing_to_do", false],
    'followed by more text' => ["The alert says:\n\nYak-Outcome: nothing_to_do\n\nI could not find the cause.", false],
]);
