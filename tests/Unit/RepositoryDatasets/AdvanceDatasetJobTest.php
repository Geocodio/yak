<?php

use App\Jobs\AdvanceDatasetJob;

it('has one try, a timeout below the queue limit and one unique job per dataset', function () {
    $job = new AdvanceDatasetJob(7);

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(870)
        ->and($job->queue)->toBe('yak-deployments')
        ->and($job->uniqueId())->toBe('7')
        ->and($job->uniqueFor)->toBe(900);
});
