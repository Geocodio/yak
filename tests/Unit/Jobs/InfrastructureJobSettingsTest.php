<?php

use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\PrepareShellUserJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;

it('lets a job without a task pass the task claim', function () {
    $ran = false;

    (new ClaimsTaskAtomically)->handle(new stdClass, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeTrue();
});

it('runs one refresh of a deployment at a time', function () {
    $middleware = (new UpdateDeploymentJob(7, 'sha'))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('deployment-refresh:7')
        ->and((new UpdateDeploymentJob(8, 'sha'))->middleware()[0]->key)->toBe('deployment-refresh:8');
});

it('prepares one sandbox of a thread at a time, for as long as both steps can take', function () {
    $job = new PrepareShellUserJob(7);

    expect($job->uniqueId())->toBe('7')
        ->and($job->timeout)->toBeGreaterThanOrEqual(900 + 600)
        ->and($job->uniqueFor)->toBeGreaterThanOrEqual($job->timeout);
});
