<?php

use App\Support\DesktopPaths;

it('refuses a path that leaves this Yak or enters a sign-in page', function (string $path): void {
    expect(DesktopPaths::isAllowed($path))->toBeFalse();
})->with(['', 'threads', '//evil.example', '/\\evil.example', 'https://evil.example', "/a\r\nb", '/desktop/session', '/desktop', '/login', '/login/', '/LOGIN', '/login?next=/', '/logout', '/%64esktop/session', '/./login', '/x/../login', '/%2e/logout', '/x/../desktop/session', '/desktop\\session', '/a%5cb']);

it('accepts an ordinary page, with a query string or a fragment', function (string $path): void {
    expect(DesktopPaths::isAllowed($path))->toBeTrue();
})->with(['/', '/threads/new', '/threads/abcd1234?tab=files', '/settings/devices#top', '/device?code=../login']);

it('accepts 2048 characters and refuses one more', function (): void {
    expect(DesktopPaths::isAllowed('/' . str_repeat('a', 2047)))->toBeTrue()
        ->and(DesktopPaths::isAllowed('/' . str_repeat('a', 2048)))->toBeFalse();
});

it('drops the query string and fragment before a path reaches a log', function (): void {
    expect(DesktopPaths::withoutQuery('/device?code=ABCD-1234#top'))->toBe('/device');
});
