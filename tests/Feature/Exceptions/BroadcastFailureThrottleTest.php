<?php

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Debug\ExceptionHandler;

it('reports a broadcast outage once a minute, not once per event', function (): void {
    $handler = app(ExceptionHandler::class);
    $failure = new BroadcastException('Pusher error: cURL error 7: Failed to connect to 127.0.0.1 port 8080');

    expect($handler->shouldReport($failure))->toBeTrue()
        ->and($handler->shouldReport($failure))->toBeFalse();

    $this->travel(61)->seconds();

    expect($handler->shouldReport($failure))->toBeTrue();
});
