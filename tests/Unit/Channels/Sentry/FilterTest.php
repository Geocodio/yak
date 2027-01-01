<?php

use App\Channels\Sentry\Filter as SentryFilter;

it('rejects the errors that have no code fix', function (string $culprit, string $title, ?string $reason) {
    expect(SentryFilter::rejectionReason($culprit, $title))->toBe($reason);
})->with([
    'font-src' => ['font-src', 'Some error', 'csp_violation'],
    'script-src-elem' => ['script-src-elem', 'Some error', 'csp_violation'],
    'style-src-elem' => ['style-src-elem', 'Some error', 'csp_violation'],
    'img-src' => ['img-src', 'Some error', 'csp_violation'],
    'connect-src' => ['connect-src', 'Some error', 'csp_violation'],
    'frame-src' => ['frame-src', 'Some error', 'csp_violation'],
    'media-src' => ['media-src', 'Some error', 'csp_violation'],
    'object-src' => ['object-src', 'Some error', 'csp_violation'],
    'script-src' => ['script-src', 'Some error', 'csp_violation'],
    'style-src' => ['style-src', 'Some error', 'csp_violation'],
    'default-src' => ['default-src', 'Some error', 'csp_violation'],
    'directive in capitals' => ['FONT-SRC', 'Some error', 'csp_violation'],
    'title starts with Blocked' => ['app/main.js', 'Blocked inline script execution', 'csp_violation'],
    'RedisException in the title' => ['', 'RedisException: Connection lost', 'transient_error'],
    'RedisException in the culprit' => ['RedisException', 'Some title', 'transient_error'],
    'Predis' => ['Predis\\Connection\\ConnectionException', 'Connection error', 'transient_error'],
    'DNS' => ['', 'php_network_getaddresses: getaddrinfo failed', 'transient_error'],
    'deadline' => ['', 'context deadline exceeded', 'transient_error'],
    'refused, any case' => ['', 'connection REFUSED', 'transient_error'],
    'timed out' => ['', 'Operation timed out', 'transient_error'],
    'CSP wins over transient' => ['font-src', 'RedisException', 'csp_violation'],
    'application error' => ['app/handler.js', 'TypeError: Cannot read property', null],
    'Blocked later in the title' => ['app/handler.js', 'User Blocked by admin', null],
]);
