<?php

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;

/*
 * The web server of the browser tests (amphp/http-server) writes the end of a chunked body after an answer that has no
 * body. The browser reads those bytes as the start of the next answer on the same connection and drops that answer
 * (net::ERR_INVALID_HTTP_RESPONSE), so a page that gets one 204 loses a script, a font or a request at random. With a
 * length in the headers the server writes no body at all.
 */
pest()->beforeEach(function (): void {
    Event::listen(RequestHandled::class, function (RequestHandled $handled): void {
        if ($handled->response->isEmpty()) {
            $handled->response->headers->set('Content-Length', '0');
        }
    });
})->in(__DIR__ . '/../Browser');
