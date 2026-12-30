<?php

use App\Services\PreviewAccess;

it('accepts only paths on the same host', function (string $path, bool $isAccepted) {
    expect((new PreviewAccess)->isSameHostPath($path))->toBe($isAccepted);
})->with([
    ['/', true],
    ['/page?x=1&y=//z', true],
    ['', false],
    ['page', false],
    ['//evil.example.net', false],
    ['https://evil.example.net', false],
    ['/\\evil.example.net', false],
    ["/\t/evil.example.net", false],
    ["/\n/evil.example.net", false],
    ["/\r/evil.example.net", false],
    ["/\x00/evil.example.net", false],
    ["/a\x7f", false],
    ['/a b', false],
    [' //evil.example.net', false],
]);
