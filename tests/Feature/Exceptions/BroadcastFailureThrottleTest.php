<?php

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Cache;

const REVERB_REFUSED = 'Pusher error: cURL error 7: Failed to connect to yak port 80 after 0 ms: Could not connect to server.';

function isBroadcastFailureReported(string $message): bool
{
    return app(ExceptionHandler::class)->shouldReport(new BroadcastException($message));
}

it('reports a broadcast failure once a minute, not once per event', function (): void {
    $refusedKey = 'Pusher error: Authentication signature invalid.';

    expect(isBroadcastFailureReported($refusedKey))->toBeTrue()
        ->and(isBroadcastFailureReported($refusedKey))->toBeFalse();

    $this->travel(61)->seconds();

    expect(isBroadcastFailureReported($refusedKey))->toBeTrue();
});

it('stays quiet while Reverb restarts and reports an outage that goes on', function (string $message): void {
    $this->freezeTime();

    foreach (range(1, 5) as $minute) {
        expect(isBroadcastFailureReported($message))->toBeFalse();
        $this->travel(1)->minutes();
    }

    expect(isBroadcastFailureReported($message))->toBeTrue();
})->with([
    'the container refuses connections' => REVERB_REFUSED,
    'nginx is up before Reverb' => "Pusher error: <html>\r\n<head><title>502 Bad Gateway</title></head>.",
]);

it('counts the restart of a later deploy as a new one', function (): void {
    expect(isBroadcastFailureReported(REVERB_REFUSED))->toBeFalse();

    $this->travel(10)->minutes();

    expect(isBroadcastFailureReported(REVERB_REFUSED))->toBeFalse();
});

it('reports an outage when the cache cannot say how long it lasts', function (): void {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('The cache is down.'));

    expect(isBroadcastFailureReported(REVERB_REFUSED))->toBeTrue();
});
