<?php

use App\Enums\NotificationType;
use App\Services\YakPersonality;

it('has a fallback message for each notification type', function (NotificationType $type, string $expected) {
    expect(YakPersonality::fallback($type, 'test'))->toBe($expected);
})->with([
    [NotificationType::Acknowledgment, 'On it — test 🐃'],
    [NotificationType::Progress, 'test ⏳'],
    [NotificationType::Clarification, 'Need some input: test ❓'],
    [NotificationType::Result, 'test ✅'],
    [NotificationType::Retry, 'Retrying, test 🔄'],
    [NotificationType::Error, 'test 🚨'],
    [NotificationType::Expiry, 'This one timed out. ⏰'],
]);
