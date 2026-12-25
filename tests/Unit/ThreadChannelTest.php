<?php

use App\Models\Thread;
use App\Services\Threads\ThreadChannel;

test('names a channel and its keys with the server', function (string $channel, ?int $threadId, string $server, string $outKey) {
    expect(ThreadChannel::threadId($channel))->toBe($threadId)
        ->and(ThreadChannel::server($channel))->toBe($server)
        ->and(ThreadChannel::key($channel, 'out'))->toBe($outKey)
        ->and(ThreadChannel::fromKey($outKey, 'out'))->toBe($channel);
})->with([
    ['threads:5', 5, 'local', 'threads:5:out'],
    ['threads:5@runner-1', 5, 'runner-1', 'threads:5:out@runner-1'],
    ['runs:7', null, 'local', 'runs:7:out'],
    ['runs:7@runner-1', null, 'runner-1', 'runs:7:out@runner-1'],
]);

test('builds channels of threads and runs', function () {
    $thread = new Thread(['sandbox_host' => 'runner-1']);
    $thread->id = 5;

    expect(ThreadChannel::for($thread))->toBe('threads:5@runner-1')
        ->and(ThreadChannel::for(tap(new Thread, fn (Thread $local) => $local->id = 5)))->toBe('threads:5')
        ->and(ThreadChannel::forRun(7))->toBe('runs:7')
        ->and(ThreadChannel::forRun(7, 'runner-1'))->toBe('runs:7@runner-1')
        ->and(ThreadChannel::key('threads:5@runner-1', 'in'))->toBe('threads:5:in@runner-1');
});
