<?php

use App\Models\DeviceLiveActivity;
use App\Models\DevicePushToken;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('serves the phone routes to a paired phone only', function () {
    Queue::fake();
    fakeApns();
    $token = ['token' => str_repeat('ab', 32), 'environment' => 'production'];
    $user = User::factory()->create(['name' => 'Test person']);
    // A real thread: a missing one answers before the device kind is checked.
    $thread = appThreadPath(privateThreadOf($user, ['public_id' => 'd0e515ef']));
    // [method, path, body, is for phones only]
    $routes = [
        ['PUT', '/api/app/v1/push-tokens/alert', $token, true],
        ['DELETE', '/api/app/v1/push-tokens/alert', [], true],
        ['PUT', '/api/app/v1/push-tokens/widget', $token, true],
        ['DELETE', '/api/app/v1/push-tokens/widget', [], true],
        ['GET', '/api/app/v1/notifications', [], false],
        ['PUT', '/api/app/v1/notifications', ['events' => ['needs_you' => false]], false],
        ['PUT', '/api/app/v1/live-activities', ['threads' => []], true],
        ['POST', '/api/app/v1/push-tokens/alert/test', [], true],
        ['POST', "{$thread}/live-activity-channel", [], true],
        ['POST', '/api/app/v1/web-session', ['path' => '/app/embed/threads/d0e515ef'], true],
        ['POST', '/api/app/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-thread.d0e515ef'], false],
        ['GET', "{$thread}/diff", [], false],
        ['GET', "{$thread}/diff/files/1", [], false],
        ['POST', "{$thread}/pull-request", [], false],
        ['GET', "{$thread}/pull-requests", [], false],
        ['PUT', "{$thread}/pull-requests/order", ['order' => [1]], false],
        ['POST', "{$thread}/pull-requests/1/fix", [], false],
        ['POST', "{$thread}/pull-requests/merge", [], false],
    ];
    [$revoked, $revokedHeaders] = phoneWithHeaders(['user_id' => $user->id]);
    $revoked->update(['revoked_at' => now()]);
    [, $computerHeaders] = phoneWithHeaders(['user_id' => $user->id], isPhone: false);
    [, $macHeaders] = macWithHeaders(['user_id' => $user->id]);
    $refusal = fn (string $method, string $path, array $body, array $headers): array => [
        "{$method} {$path}",
        ($response = $this->json($method, $path, $body, $headers))->status(),
        $response->json('error'),
    ];

    foreach ($routes as [$method, $path, $body, $isPhoneOnly]) {
        $route = "{$method} {$path}";

        expect($refusal($method, $path, $body, ['X-Yak-Protocol' => '1']))->toBe([$route, 401, 'unauthenticated'])
            ->and($refusal($method, $path, $body, $revokedHeaders))->toBe([$route, 401, 'device_revoked'])
            ->and($refusal($method, $path, $body, $computerHeaders))->toBe([$route, 401, 'invalid_token']);

        if ($isPhoneOnly) {
            expect($refusal($method, $path, $body, $macHeaders))->toBe([$route, 403, 'wrong_device_kind']);
        }
    }

    expect(DevicePushToken::query()->count())->toBe(0)->and(DeviceLiveActivity::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});
