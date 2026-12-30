<?php

use App\Jobs\AnswerReviewRequestJob;
use App\Jobs\QuietPeriodReviewJob;
use App\Jobs\StartSecondRoundJob;

it('gives each job that reads a pull request from GitHub three tries, outside the short limit of the webhook queue', function () {
    $jobs = [new StartSecondRoundJob(1, 7, 'threads_resolved'), new QuietPeriodReviewJob(1, 7, 'sha-new')];

    expect(array_map(fn (object $job): array => [$job->queue, $job->tries, $job->backoff], $jobs))->toBe(array_fill(0, 2, ['yak-interactive', 3, [30, 120]]))
        ->and([(new AnswerReviewRequestJob(1, 7))->tries, (new AnswerReviewRequestJob(1, 7))->backoff])->toBe([3, [30, 120]]);
});
