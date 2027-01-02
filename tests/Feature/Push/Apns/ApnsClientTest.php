<?php

use App\Models\DevicePushToken;
use App\Models\Thread;
use App\Services\Push\Apns\ApnsClient;
use App\Services\Push\Apns\ApnsConfig;
use App\Services\Push\Apns\ApnsPayloads;
use App\Services\Push\Apns\ApnsProviderToken;
use App\Services\Push\Apns\ApnsResponse;
use App\Services\Push\Apns\ApnsTokenFailures;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00', 'UTC'));
});

function apnsBearer(Request $request): string
{
    return substr($request->header('Authorization')[0], strlen('Bearer '));
}

function secp384Key(): string
{
    openssl_pkey_export(openssl_pkey_new(['curve_name' => 'secp384r1', 'private_key_type' => OPENSSL_KEYTYPE_EC]), $pem);

    return $pem;
}

it('sends each kind of push with the headers Apple needs', function (Closure $send, string $url, array $headers, array $body, string $environment = 'production') {
    fakeApns(environment: $environment);

    $response = $send(app(ApnsClient::class));

    $request = Http::recorded()[0][0];
    $sent = [];
    foreach (['apns-push-type', 'apns-topic', 'apns-priority', 'apns-expiration', 'apns-collapse-id', 'apns-channel-id'] as $name) {
        if ($request->hasHeader($name)) {
            $sent[$name] = $request->header($name)[0];
        }
    }
    expect($response->isSuccess())->toBeTrue()
        ->and($request->method())->toBe('POST')
        ->and($request->url())->toBe($url)
        ->and($sent)->toBe($headers)
        ->and($request->data())->toBe($body)
        ->and(explode('.', apnsBearer($request)))->toHaveCount(3);
})->with([
    'alert' => [
        fn (ApnsClient $client) => $client->sendAlert('abc', ['aps' => ['alert' => 'Hi']], 'collapse-1'),
        'https://api.push.apple.com/3/device/abc',
        ['apns-push-type' => 'alert', 'apns-topic' => 'com.example.yak', 'apns-priority' => '10', 'apns-expiration' => '1794916800', 'apns-collapse-id' => 'collapse-1'],
        ['aps' => ['alert' => 'Hi']],
    ],
    'alert on a sandbox instance' => [
        fn (ApnsClient $client) => $client->sendAlert('abc', ['aps' => []], 'c'),
        'https://api.sandbox.push.apple.com/3/device/abc',
        ['apns-push-type' => 'alert', 'apns-topic' => 'com.example.yak', 'apns-priority' => '10', 'apns-expiration' => '1794916800', 'apns-collapse-id' => 'c'],
        ['aps' => []],
        'sandbox',
    ],
    'widget reload' => [
        fn (ApnsClient $client) => $client->sendWidgetReload('abc', ['aps' => ['content-changed' => true]]),
        'https://api.push.apple.com/3/device/abc',
        ['apns-push-type' => 'widgets', 'apns-topic' => 'com.example.yak.push-type.widgets', 'apns-priority' => '5', 'apns-expiration' => '1794834000', 'apns-collapse-id' => 'widget-reload'],
        ['aps' => ['content-changed' => true]],
    ],
    'live activity start' => [
        fn (ApnsClient $client) => $client->sendLiveActivityStart('abc', ['aps' => ['event' => 'start']]),
        'https://api.push.apple.com/3/device/abc',
        ['apns-push-type' => 'liveactivity', 'apns-topic' => 'com.example.yak.push-type.liveactivity', 'apns-priority' => '10'],
        ['aps' => ['event' => 'start']],
    ],
    'broadcast' => [
        fn (ApnsClient $client) => $client->broadcast('dGVzdA==', ['aps' => ['event' => 'update']], 5),
        'https://api.push.apple.com/4/broadcasts/apps/com.example.yak',
        ['apns-push-type' => 'liveactivity', 'apns-priority' => '5', 'apns-channel-id' => 'dGVzdA=='],
        ['aps' => ['event' => 'update']],
    ],
]);

it('creates a channel and deletes it, counting a missing channel as deleted', function (int $status, string $reason) {
    fakeApns(['api-manage-broadcast.push.apple.com:2196/*' => Http::sequence()
        ->push('', 201, ['apns-channel-id' => 'dGVzdC1jaGFubmVs'])
        ->push(['reason' => $reason], $status)]);

    $created = app(ApnsClient::class)->createChannel();
    $deleted = app(ApnsClient::class)->deleteChannel('dGVzdC1jaGFubmVs');

    [$create, $delete] = apnsRequests('/channels');
    expect($created->channelId)->toBe('dGVzdC1jaGFubmVs')
        ->and($create->url())->toBe('https://api-manage-broadcast.push.apple.com:2196/1/apps/com.example.yak/channels')
        ->and($create->data())->toBe(['message-storage-policy' => 1, 'push-type' => 'LiveActivity'])
        ->and($delete->method())->toBe('DELETE')
        ->and($delete->header('apns-channel-id'))->toBe(['dGVzdC1jaGFubmVs'])
        ->and($deleted->isSuccess())->toBeTrue();
})->with([[404, 'ChannelNotFound'], [400, 'ChannelNotRegistered']]);

it('renews a refused provider token and repeats the request once', function () {
    fakeApns([
        'api.push.apple.com/*' => Http::sequence()
            ->push(['reason' => 'ExpiredProviderToken'], 403)
            ->push('', 200)
            ->push(['reason' => 'InvalidProviderToken'], 403)
            ->push(['reason' => 'InvalidProviderToken'], 403),
        'api-manage-broadcast.push.apple.com:2196/*' => Http::response(['reason' => 'ExpiredProviderToken'], 403),
    ]);
    $client = app(ApnsClient::class);

    expect($client->sendAlert('abc', [], 'c')->isSuccess())->toBeTrue();
    $requests = apnsRequests('/3/device/');
    expect($requests)->toHaveCount(2)
        ->and(apnsBearer($requests[1]))->not->toBe(apnsBearer($requests[0]));

    $this->travel(1)->seconds();
    expect($client->sendAlert('abc', [], 'c')->isProviderTokenProblem())->toBeTrue()
        ->and(apnsRequests('/3/device/'))->toHaveCount(4);

    $this->travel(1)->seconds();
    $before = app(ApnsProviderToken::class)->current();
    $this->travel(1)->seconds();
    expect($client->createChannel(false)->status)->toBe(403)
        ->and(apnsRequests('/channels'))->toHaveCount(1)
        ->and(app(ApnsProviderToken::class)->current())->not->toBe($before);
});

it('answers a timeout and an unencodable payload as retryable, without the device token', function () {
    Exceptions::fake();
    $token = str_repeat('d4', 32);
    fakeApns(['api.push.apple.com/*' => fn () => throw new ConnectionException("cURL error 28 for /3/device/{$token}")]);

    $timeout = app(ApnsClient::class)->sendAlert($token, [], 'c');
    $unencodable = app(ApnsClient::class)->sendAlert($token, ['aps' => ['alert' => "bad \xB1\x31 utf8"]], 'c');

    expect([$timeout->status, $timeout->reason, $timeout->isRetryable(), $timeout->isSuccess()])->toBe([0, 'ConnectionException', true, false])
        ->and([$unencodable->status, $unencodable->reason, $unencodable->isRetryable()])->toBe([0, 'InvalidArgumentException', true]);
    Exceptions::assertNotReported(fn (Throwable $exception) => str_contains($exception->getTraceAsString() . $exception->getMessage(), $token));
});

it('never logs, reports or stores a device token', function (Closure $answer) {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message . json_encode($event->context);
    });
    Exceptions::fake();
    $token = str_repeat('c3', 32);
    fakeApns(['api.push.apple.com/*' => $answer]);
    $row = DevicePushToken::factory()->create(['token' => $token]);

    app(ApnsTokenFailures::class)->record($row, app(ApnsClient::class)->sendWidgetReload($token, []));

    expect(implode("\n", $logged))->not->toContain($token)
        ->and((string) DevicePushToken::query()->find($row->id)?->last_error)->not->toContain($token);
    Exceptions::assertNotReported(fn (Throwable $exception) => str_contains($exception->getMessage(), $token));
})->with([
    'a bad token' => [fn () => Http::response(['reason' => 'BadDeviceToken'], 400)],
    'a timeout' => [fn () => throw new ConnectionException('cURL error 28 for https://api.push.apple.com/3/device/' . str_repeat('c3', 32))],
    'a server error' => [fn () => Http::response('', 500)],
]);

it('deletes a gone token row, stores a refusal and clears it after a send', function () {
    Exceptions::fake();
    $gone = DevicePushToken::factory()->create();
    $kept = DevicePushToken::factory()->create();
    $sent = DevicePushToken::factory()->create(['last_error' => '400 PayloadTooLarge']);

    app(ApnsTokenFailures::class)->record($gone, new ApnsResponse(410, 'Unregistered'));
    app(ApnsTokenFailures::class)->record($kept, new ApnsResponse(400, 'PayloadTooLarge'));
    app(ApnsTokenFailures::class)->record($sent, new ApnsResponse(200));

    expect(DevicePushToken::query()->find($gone->id))->toBeNull()
        ->and($kept->fresh()->last_error)->toBe('400 PayloadTooLarge')
        ->and($sent->fresh()->last_error)->toBeNull()
        ->and($sent->fresh()->last_sent_at)->not->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('signs an ES256 token and reuses it for 50 minutes', function () {
    $path = fakeApns();

    $token = app(ApnsProviderToken::class)->current();
    [$header, $claims, $signature] = explode('.', $token);
    $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
    $publicKey = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($path)))['key'];

    expect(json_decode($decode($header), true))->toBe(['alg' => 'ES256', 'kid' => 'ABC123DEFG'])
        ->and(json_decode($decode($claims), true))->toBe(['iss' => 'TEAM123456', 'iat' => 1794830400])
        ->and(strlen($decode($signature)))->toBe(64)
        ->and(openssl_verify("{$header}.{$claims}", ApnsProviderToken::rawToDer($decode($signature)), $publicKey, OPENSSL_ALGO_SHA256))->toBe(1);

    $this->travel(49)->minutes();
    expect(app(ApnsProviderToken::class)->current())->toBe($token);
    $this->travel(2)->minutes();
    expect(app(ApnsProviderToken::class)->current())->not->toBe($token);
});

it('signs once for two renewals of the same rejected token', function () {
    fakeApns();
    $old = app(ApnsProviderToken::class)->current();

    $first = app(ApnsProviderToken::class)->renew($old);
    $this->travel(1)->seconds();

    expect($first)->not->toBe($old)
        ->and(app(ApnsProviderToken::class)->renew($old))->toBe($first)
        ->and(app(ApnsProviderToken::class)->current())->toBe($first);
});

it('returns the cached token when the renewal lock is held', function () {
    // The lock wait reads the clock, so the faked sleep has to move it.
    Sleep::fake(syncWithCarbon: true);
    fakeApns();
    $old = app(ApnsProviderToken::class)->current();
    Cache::lock('apns:provider-token-renewal:ABC123DEFG', 60)->get();

    expect(app(ApnsProviderToken::class)->renew($old))->toBe($old);
});

it('never puts the key in an exception', function () {
    $path = fakeApns();
    $secondLine = trim(explode("\n", file_get_contents($path))[1]);
    unlink($path);

    try {
        app(ApnsProviderToken::class)->current();
        $this->fail('Expected a RuntimeException.');
    } catch (RuntimeException $exception) {
        $dump = $exception->getMessage() . $exception->getTraceAsString();
        expect($exception->getMessage())->toBe('APNs is not configured.')
            ->and($dump)->not->toContain('PRIVATE KEY')
            ->and($dump)->not->toContain($secondLine);
    }
});

it('is configured with a readable P-256 key, parsed once until the file changes', function () {
    Exceptions::fake();
    $path = fakeApns();
    $config = app(ApnsConfig::class);

    expect([$config->isConfigured(), $config->environment(), $config->bundleId(), $config->keyId(), $config->teamId()])
        ->toBe([true, 'production', 'com.example.yak', 'ABC123DEFG', 'TEAM123456'])
        ->and($config->privateKey())->toBeInstanceOf(OpenSSLAsymmetricKey::class)
        ->and((new ApnsConfig)->privateKey())->toBe($config->privateKey());

    config(['yak.apns.environment' => 'sandbox']);
    expect((new ApnsConfig)->isConfigured())->toBeTrue()->and((new ApnsConfig)->environment())->toBe('sandbox');
    config(['yak.apns.environment' => null]);
    expect((new ApnsConfig)->environment())->toBe('production');

    $modifiedAt = filemtime($path);
    file_put_contents($path, secp384Key());
    touch($path, $modifiedAt);

    expect((new ApnsConfig)->isConfigured())->toBeFalse();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'not an EC P-256 key'));
});

it('is not configured and says why, without the path or the file contents', function (Closure $break, string $reason) {
    Exceptions::fake();
    $path = fakeApns();
    $break($path);

    expect(app(ApnsConfig::class)->isConfigured())->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), $reason)
        && ! str_contains($exception->getMessage(), 'super secret words') && ! str_contains($exception->getMessage(), $path));
    Exceptions::assertReportedCount(1);
})->with([
    'missing key id' => [fn () => config(['yak.apns.key_id' => '']), 'incomplete'],
    'missing team id' => [fn () => config(['yak.apns.team_id' => null]), 'incomplete'],
    'missing bundle id' => [fn () => config(['yak.apns.bundle_id' => '']), 'incomplete'],
    'missing file' => [fn (string $path) => unlink($path), 'unreadable'],
    'an RSA key' => [fn (string $path) => file_put_contents($path, testRsaKey()), 'not an EC P-256 key'],
    'a different curve' => [fn (string $path) => file_put_contents($path, secp384Key()), 'not an EC P-256 key'],
    'text that is not a key' => [fn (string $path) => file_put_contents($path, 'super secret words'), 'not an EC P-256 key'],
    'an unknown environment' => [fn () => config(['yak.apns.environment' => 'staging']), 'unknown environment'],
]);

it('reports a broken key at most once an hour', function () {
    Exceptions::fake();
    file_put_contents(fakeApns(), 'not a key');

    (new ApnsConfig)->isConfigured();
    (new ApnsConfig)->isConfigured();
    Exceptions::assertReportedCount(1);

    $this->travel(61)->minutes();
    (new ApnsConfig)->isConfigured();
    Exceptions::assertReportedCount(2);
});

it('stays silent when nothing is set, and then refuses to send or hand out a key', function () {
    Exceptions::fake();
    config(['yak.apns' => ['key_path' => null, 'key_id' => null, 'team_id' => null, 'bundle_id' => null, 'environment' => null]]);
    Http::fake();

    expect(app(ApnsConfig::class)->isConfigured())->toBeFalse()
        ->and(fn () => app(ApnsConfig::class)->privateKey())->toThrow(RuntimeException::class, 'APNs is not configured.')
        ->and(fn () => app(ApnsClient::class)->sendAlert('abc', [], 'c'))->toThrow(RuntimeException::class, 'APNs is not configured.');
    Exceptions::assertNothingReported();
    Http::assertNothingSent();
});

it('builds the alert payload, active for every event but needs you', function () {
    fakeApns();
    $push = fn (string $event) => ['title' => 'Retry failed uploads', 'body' => 'Yak has a question for you.', 'url' => '/threads/d0e515ef', 'tag' => 'thread-1', 'event' => $event, 'kind' => 'thread', 'id' => 'd0e515ef'];
    $payloads = app(ApnsPayloads::class);

    expect($payloads->alert($push('needs_you'), 2))->toBe([
        'aps' => [
            'alert' => ['title' => 'Retry failed uploads', 'body' => 'Yak has a question for you.'],
            'sound' => 'default',
            'badge' => 2,
            'thread-id' => 'thread-d0e515ef',
            'interruption-level' => 'time-sensitive',
            'filter-criteria' => 'yak.example.com',
        ],
        'yak' => ['instance' => 'https://yak.example.com', 'event' => 'needs_you', 'kind' => 'thread', 'id' => 'd0e515ef', 'path' => '/threads/d0e515ef', 'needsYouCount' => 2],
    ]);

    foreach (['turn_finished', 'pull_request', 'account'] as $event) {
        expect($payloads->alert($push($event), 0)['aps']['interruption-level'])->toBe('active');
    }
});

it('builds the start, update and end of a live activity and a widget reload without thread data', function () {
    fakeApns();
    $thread = Thread::factory()->create(['public_id' => 'd0e515ef', 'title' => 'Retry failed uploads']);
    $state = ['state' => 'working', 'step' => 'Starting', 'turnStartedAt' => '2026-11-16T12:00:00+00:00', 'isPrivate' => false];
    $payloads = app(ApnsPayloads::class);

    expect($payloads->liveActivityStart($thread, $state, 'dGVzdC1jaGFubmVs', 1794830400))->toBe(['aps' => [
        'timestamp' => 1794830400,
        'event' => 'start',
        'content-state' => $state,
        'attributes-type' => 'ThreadActivityAttributes',
        'attributes' => ['instance' => 'https://yak.example.com', 'threadId' => 'd0e515ef', 'title' => 'Retry failed uploads'],
        'input-push-channel' => 'dGVzdC1jaGFubmVs',
        'stale-date' => 1794832200,
        'alert' => ['title' => 'Retry failed uploads', 'body' => 'Yak is working.'],
    ]])
        ->and($payloads->liveActivityUpdate($state, 1794830460))->toBe(['aps' => ['timestamp' => 1794830460, 'event' => 'update', 'content-state' => $state, 'stale-date' => 1794832260]])
        ->and($payloads->liveActivityEnd($state, 1794830500))->toBe(['aps' => ['timestamp' => 1794830500, 'event' => 'end', 'content-state' => $state]])
        ->and($payloads->widgetReload())->toBe(['aps' => ['content-changed' => true]]);
});
