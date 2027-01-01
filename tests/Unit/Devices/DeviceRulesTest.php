<?php

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Models\DeviceAuthorization;
use App\Services\Devices\DeviceTokens;

it('generates tokens and codes in their formats and hashes them with sha256', function (): void {
    $tokens = new DeviceTokens;

    expect($tokens->generate())->toMatch('/^yakdev_[A-Za-z0-9]{40}$/')
        ->and($tokens->hash('yakdev_abc'))->toBe(hash('sha256', 'yakdev_abc'))
        ->and($tokens->generateCode())->toMatch('/^[A-Za-z0-9]{40}$/');

    for ($sample = 0; $sample < 200; $sample++) {
        expect($tokens->generateUserCode())->toMatch('/^[BCDFGHJKLMNPQRSTVWXZ2-9]{4}-[BCDFGHJKLMNPQRSTVWXZ2-9]{4}$/');
    }
});

it('looks up no device for something that is not a device token', function (?string $bearerToken): void {
    // Without an app there is no database, so reaching a query would fail.
    expect((new DeviceTokens)->resolve($bearerToken))->toBeNull();
})->with([null, '', str_repeat('a', 40)]);

it('calls a device stale after 90 days without use, counted from pairing when it never connected', function (?int $seenDaysAgo, int $createdDaysAgo, bool $isStale): void {
    freezeTestClock();
    $device = (new Device)->setDateFormat('Y-m-d H:i:s');
    $device->last_seen_at = $seenDaysAgo === null ? null : now()->subDays($seenDaysAgo);
    $device->created_at = now()->subDays($createdDaysAgo);

    expect($device->isStale())->toBe($isStale);
})->with([[89, 400, false], [91, 400, true], [null, 89, false], [null, 91, true]]);

it('uses the app API for phones and Macs only', function (): void {
    expect(array_map(fn (DeviceKind $kind): bool => $kind->usesApp(), DeviceKind::cases()))->toBe([false, true, true]);
});

it('treats an authorization as expired once its time has passed', function (): void {
    freezeTestClock();
    $authorization = (new DeviceAuthorization)->setDateFormat('Y-m-d H:i:s');

    $authorization->expires_at = now()->subSecond();
    expect($authorization->isExpired())->toBeTrue();

    $authorization->expires_at = now()->addSecond();
    expect($authorization->isExpired())->toBeFalse();
});
