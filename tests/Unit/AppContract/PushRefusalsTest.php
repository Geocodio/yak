<?php

use App\Services\Push\Apns\PushRefusals;

it('gives every known reason of Apple its own sentence', function () {
    $reasons = ['BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic', 'TopicDisallowed', 'InvalidProviderToken', 'ExpiredProviderToken', 'BadEnvironmentKeyInToken', 'BroadcastFeatureNotEnabled', 'SomethingNew'];
    $refusals = array_map(PushRefusals::rejected(...), $reasons);
    $messages = array_map(fn (Exception $refusal): string => $refusal->getMessage(), $refusals);

    // The two provider token reasons share one sentence on purpose: the admin fixes both the same way.
    expect(array_unique($messages))->toHaveCount(count($reasons) - 1)
        ->and($messages[8])->toContain('SomethingNew')
        ->and(implode(' ', $messages))->not->toContain('\\')
        ->and(implode(' ', $messages))->not->toContain('Exception')
        ->and([$refusals[0]->errorCode, $refusals[0]->status, $refusals[0]->details])->toBe(['push_rejected', 409, ['reason' => 'BadDeviceToken']]);
});

it('tells which build the other environment needs', function () {
    $toProduction = PushRefusals::environmentMismatch('production', 'sandbox');

    expect($toProduction->errorCode)->toBe('push_environment_mismatch')
        ->and($toProduction->details)->toBe(['expected' => 'production', 'given' => 'sandbox'])
        ->and($toProduction->getMessage())->toContain('TestFlight')
        ->and(PushRefusals::environmentMismatch('sandbox', 'production')->getMessage())->toBe('This Yak sends notifications to development builds only. Install a development build to get notifications.');
});
