<?php

use App\Models\Thread;
use App\Services\Threads\ThreadSandbox;

it('keeps a sandbox held until every holder has released it', function () {
    $thread = Thread::factory()->create();
    $sandbox = app(ThreadSandbox::class);

    $sandbox->holdAwake($thread, 600);
    $sandbox->holdAwake($thread, 600, 'setup:7');
    $sandbox->releaseHold($thread);

    expect($sandbox->isHeld($thread))->toBeTrue();

    $sandbox->releaseHold($thread, 'setup:7');

    expect($sandbox->isHeld($thread))->toBeFalse();
});

it('lets a hold that its holder never released run out', function () {
    $thread = Thread::factory()->create();
    $sandbox = app(ThreadSandbox::class);

    $sandbox->holdAwake($thread, 60, 'setup:7');
    $sandbox->holdAwake($thread, 600);
    $this->travel(61)->seconds();

    $sandbox->releaseHold($thread);

    expect($sandbox->isHeld($thread))->toBeFalse();
});
