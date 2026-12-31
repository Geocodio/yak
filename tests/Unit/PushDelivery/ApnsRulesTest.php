<?php

use App\Enums\ThreadBlockReason;
use App\Jobs\Push\BroadcastLiveActivityJob;
use App\Jobs\Push\DeleteLiveActivityChannelJob;
use App\Jobs\Push\SendApnsAlertJob;
use App\Jobs\Push\SendPendingStepUpdateJob;
use App\Jobs\Push\StartLiveActivityJob;
use App\Services\Push\Apns\ApnsPayloads;
use App\Services\Push\Apns\ApnsProviderToken;
use App\Services\Push\Apns\ApnsResponse;
use App\Services\Push\Apns\PushRefusals;
use App\Services\Push\LiveActivities\LiveActivitySteps;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

it('classifies Apple answers', function (int $status, ?string $reason, string $expected) {
    $response = new ApnsResponse($status, $reason);

    expect(implode(' ', array_keys(array_filter([
        'gone' => $response->isTokenGone(),
        'provider' => $response->isProviderTokenProblem(),
        'retryable' => $response->isRetryable(),
        'success' => $response->isSuccess(),
    ]))))->toBe($expected);
})->with([
    'bad device token' => [400, 'BadDeviceToken', 'gone'],
    'wrong topic' => [400, 'DeviceTokenNotForTopic', 'gone'],
    'unregistered' => [410, 'Unregistered', 'gone'],
    'invalid provider token' => [403, 'InvalidProviderToken', 'provider'],
    'too many requests' => [429, 'TooManyRequests', 'retryable'],
    'server error' => [500, null, 'retryable'],
    'unavailable' => [503, 'ServiceUnavailable', 'retryable'],
    'payload too large' => [400, 'PayloadTooLarge', ''],
    'ok' => [200, null, 'success'],
]);

it('pads each half of a signature to 32 bytes', function () {
    expect(ApnsProviderToken::derToRaw("\x30\x08\x02\x02\x00\x80\x02\x02\x01\x02"))
        ->toBe(str_pad("\x80", 32, "\x00", STR_PAD_LEFT) . str_pad("\x01\x02", 32, "\x00", STR_PAD_LEFT));
});

it('writes a signature back as two DER integers, with a zero byte only before a high bit', function () {
    $raw = str_pad("\x7F", 32, "\x01") . str_pad("\x80", 32, "\x01");

    expect(ApnsProviderToken::rawToDer($raw))
        ->toBe("\x30\x45\x02\x20" . substr($raw, 0, 32) . "\x02\x21\x00" . substr($raw, 32));
});

it('hashes a collapse id to 32 hex characters', function () {
    $id = ApnsPayloads::collapseId('run-7');

    expect($id)->toMatch('/^[0-9a-f]{32}$/')
        ->and(ApnsPayloads::collapseId('run-7'))->toBe($id)
        ->and(ApnsPayloads::collapseId('run-8'))->not->toBe($id);
});

it('gives every refusal a stable code and a sentence', function () {
    $unavailable = PushRefusals::unavailable();
    $production = PushRefusals::environmentMismatch('production', 'sandbox');

    expect([$unavailable->errorCode, $unavailable->status])->toBe(['push_unavailable', 409])
        ->and(PushRefusals::noToken()->errorCode)->toBe('no_push_token')
        ->and($production->errorCode)->toBe('push_environment_mismatch')
        ->and($production->details)->toBe(['expected' => 'production', 'given' => 'sandbox'])
        ->and($production->getMessage())->toBe('This Yak sends notifications to production builds only. Install the build from TestFlight to get notifications.')
        ->and(PushRefusals::environmentMismatch('sandbox', 'production')->getMessage())->toBe('This Yak sends notifications to development builds only. Install a development build to get notifications.');
});

it('explains each Apple reason and names an unknown one', function (string $reason, bool $isKnown) {
    $refusal = PushRefusals::rejected($reason);

    expect($refusal->errorCode)->toBe('push_rejected')
        ->and($refusal->details)->toBe(['reason' => $reason])
        ->and(str_contains($refusal->getMessage(), $reason))->toBe(! $isKnown);
})->with([
    ['BadDeviceToken', true], ['Unregistered', true], ['DeviceTokenNotForTopic', true], ['TopicDisallowed', true],
    ['InvalidProviderToken', true], ['ExpiredProviderToken', true], ['BadEnvironmentKeyInToken', true],
    ['BroadcastFeatureNotEnabled', true], ['SomethingNew', false],
]);

it('queues every push job after the commit', function (string $class) {
    expect(is_subclass_of($class, ShouldQueueAfterCommit::class))->toBeTrue();
})->with([
    SendApnsAlertJob::class,
    StartLiveActivityJob::class,
    BroadcastLiveActivityJob::class,
    SendPendingStepUpdateJob::class,
    DeleteLiveActivityChannelJob::class,
]);

it('waits at most 2 seconds for presence', function () {
    $connections = (require dirname(__DIR__, 3) . '/config/broadcasting.php')['connections'];

    foreach (['reverb', 'pusher'] as $connection) {
        expect($connections[$connection]['client_options'])->toMatchArray(['timeout' => 2, 'connect_timeout' => 2]);
    }
});

it('labels a tool without showing its input', function (string $tool, string $label) {
    expect(LiveActivitySteps::forTool($tool))->toBe($label)->and(strlen($label))->toBeLessThanOrEqual(40);
})->with([
    ['Bash', 'Running a command'],
    ['Read', 'Reading files'],
    ['Grep', 'Searching the code'],
    ['Glob', 'Searching the code'],
    ['Edit', 'Editing files'],
    ['Write', 'Editing files'],
    ['MultiEdit', 'Editing files'],
    ['NotebookEdit', 'Editing files'],
    ['WebFetch', 'Looking something up'],
    ['WebSearch', 'Looking something up'],
    ['Task', 'Working'],
]);

it('keeps the waiting and starting labels within 40 characters', function () {
    foreach (ThreadBlockReason::cases() as $reason) {
        expect(strlen((string) LiveActivitySteps::forWaiting($reason)))->toBeLessThanOrEqual(40);
    }

    expect(strlen(LiveActivitySteps::STARTING))->toBeLessThanOrEqual(40);
});
