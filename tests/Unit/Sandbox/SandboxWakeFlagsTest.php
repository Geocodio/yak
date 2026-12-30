<?php

use App\DataTransferObjects\SandboxWake;

test('each way to make a wake result sets its own flags', function (string $factory, array $expected) {
    $wake = SandboxWake::$factory();

    expect([$wake->ready, $wake->waitingForSlot, $wake->restoring, $wake->wakingElsewhere])->toBe($expected);
})->with([
    ['ready', [true, false, false, false]],
    ['waitingForSlot', [false, true, false, false]],
    ['restoring', [false, false, true, false]],
    ['wakingElsewhere', [false, false, true, true]],
]);
