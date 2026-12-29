<?php

use App\Jobs\BackfillPullRequestDescriptionJob;
use App\Jobs\RenderThemeSampleJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;

it('queues one description backfill per pull request', function (): void {
    $job = new BackfillPullRequestDescriptionJob('acme/web', 9);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe('acme/web#9');
});

it('queues one description sync per pull request, never overlapping, and lets it wait', function (): void {
    $job = new SyncPullRequestDescriptionJob('acme/web', 9);
    $middleware = $job->middleware()[0];

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe('acme/web#9')
        ->and($middleware)->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware->key)->toBe('acme/web#9')
        ->and($middleware->releaseAfter)->toBe(15)
        ->and($middleware->expiresAfter)->toBe(300)
        ->and($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(15)->getTimestamp())
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->backoff)->toBe([10, 60]);
});

it('renders the theme sample on the render queue', function (): void {
    expect((new RenderThemeSampleJob)->queue)->toBe('yak-render');
});
