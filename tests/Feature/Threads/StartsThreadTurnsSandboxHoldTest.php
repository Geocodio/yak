<?php

use App\Jobs\RunYakJob;
use App\Models\Thread;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
});

it('holds the sandbox awake from the wake until the turn is sent, so a pause cannot freeze the checkout', function () {
    $context = pendingRunYak();
    $sandbox = app(ThreadSandbox::class);
    $events = [];

    $sandbox->shouldReceive('holdAwake')->once()->andReturnUsing(function (Thread $thread, int $seconds, string $holder) use (&$events, $context) {
        $events[] = ['hold', $thread->id, $seconds, $holder, count($context['shell']->commandsMatching('git fetch'))];
    });
    $sandbox->shouldReceive('releaseHold')->once()->andReturnUsing(function (Thread $thread, string $holder) use (&$events, &$context) {
        $events[] = ['release', $thread->id, $holder, count(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'))];
    });

    (new RunYakJob($context['task']))->handle();

    expect($events)->toBe([
        ['hold', $context['thread']->id, 900, "setup:{$context['task']->id}", 0],
        ['release', $context['thread']->id, "setup:{$context['task']->id}", 1],
    ])->and($context['shell']->commandsMatching('git fetch'))->not->toBeEmpty();
});

it('releases the hold when the setup fails', function () {
    $context = pendingRunYak();
    $context['shell']->failCommand('git fetch');
    $sandbox = app(ThreadSandbox::class);

    $sandbox->shouldReceive('holdAwake')->once();
    $sandbox->shouldReceive('releaseHold')->once();

    (new RunYakJob($context['task']))->handle();
});
