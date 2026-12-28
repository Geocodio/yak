<?php

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Cache;

it('reports a broadcast failure once a minute, not once per event', function (): void {
    $handler = app(ExceptionHandler::class);
    $failure = new BroadcastException('Pusher error: The data content of this event exceeds the allowed maximum.');

    expect($handler->shouldReport($failure))->toBeTrue()
        ->and($handler->shouldReport($failure))->toBeFalse();

    $this->travel(61)->seconds();

    expect($handler->shouldReport($failure))->toBeTrue();
});

it('reports an unreachable Reverb only once it stays away longer than a deploy takes', function (string $message): void {
    $this->freezeTime();
    $handler = app(ExceptionHandler::class);
    $failure = new BroadcastException($message);

    foreach (range(0, 4) as $minute) {
        expect($handler->shouldReport($failure))->toBeFalse("reported after {$minute} minutes");
        $this->travel(1)->minutes();
    }

    expect($handler->shouldReport($failure))->toBeTrue()
        ->and($handler->shouldReport($failure))->toBeFalse();
})->with([
    'refused' => 'Pusher error: cURL error 7: Failed to connect to yak port 80 after 0 ms: Could not connect to server.',
    'no such host' => 'Pusher error: cURL error 6: Could not resolve host: yak.',
    'timed out' => 'Pusher error: cURL error 28: Connection timed out after 2002 milliseconds.',
    'nginx is up before Reverb' => 'Pusher error: <html><head><title>502 Bad Gateway</title></head></html>.',
]);

it('counts two deploys as two outages', function (): void {
    $handler = app(ExceptionHandler::class);
    $failure = new BroadcastException('Pusher error: cURL error 7: Failed to connect to yak port 80');

    expect($handler->shouldReport($failure))->toBeFalse();

    $this->travel(6)->minutes();

    expect($handler->shouldReport($failure))->toBeFalse();
});

it('reports an unreachable Reverb when the cache is down too', function (): void {
    $handler = app(ExceptionHandler::class);
    Cache::shouldReceive('get')->andThrow(new RuntimeException('Cache is down'));

    expect($handler->shouldReport(new BroadcastException('Pusher error: cURL error 7: Failed to connect to yak port 80')))->toBeTrue();
});
