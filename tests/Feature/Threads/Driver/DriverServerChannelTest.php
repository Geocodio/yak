<?php

use App\DataTransferObjects\StreamEntry;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadDriver;

function exitedEntry(string $channel, array $line = ['type' => 'broker.runner_exited', 'generation' => 1, 'exit_code' => 0], bool $fromBroker = true): StreamEntry
{
    return app(BrokerStreams::class)->pushOut($channel, 1, 1, $line, $fromBroker);
}

it('ignores a line of a server that is not the thread\'s', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);
    $before = $thread->fresh()->getAttributes();
    $driver = app(ThreadDriver::class);

    $driver->handle(exitedEntry("threads:{$thread->id}"));
    $driver->handle(exitedEntry("threads:{$thread->id}", ['type' => 'stream_event', 'event' => []], false));
    $driver->failTurnOf(exitedEntry("threads:{$thread->id}"));

    expect($thread->fresh()->getAttributes())->toBe($before)
        ->and($thread->fresh()->applied_generation)->toBe(0);
});

it('applies a line of the thread\'s own server', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);

    app(ThreadDriver::class)->handle(exitedEntry("threads:{$thread->id}@runner-1"));

    expect($thread->fresh()->applied_generation)->toBe(1);
});
