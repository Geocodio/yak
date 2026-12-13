<?php

use Illuminate\Support\Facades\Route;

use function Amp\Socket\connect;

it('leaves nothing on the connection after an answer without content', function () {
    Route::get('/without-content', fn () => response()->noContent());

    $address = parse_url(visit('/login')->url());
    $socket = connect("{$address['host']}:{$address['port']}");
    $socket->write("GET /without-content HTTP/1.1\r\nHost: {$address['host']}\r\n\r\nGET /login HTTP/1.1\r\nHost: {$address['host']}\r\nConnection: close\r\n\r\n");

    $answers = '';
    while (($bytes = $socket->read()) !== null) {
        $answers .= $bytes;
    }

    [$withoutContent, $next] = explode("\r\n\r\n", $answers, 2);

    expect($withoutContent)->toStartWith('HTTP/1.1 204')->and($next)->toStartWith('HTTP/1.1 200');
});
