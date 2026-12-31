<?php

use App\Channels\Drone\BuildScanner;
use App\Channels\Drone\DroneChannel;
use App\Channels\Drone\HealthCheck;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('needs a URL and a token, and offers only a build scanner and a health check', function (): void {
    $channel = new DroneChannel;
    config()->set('yak.channels.drone', ['url' => 'https://drone.example', 'token' => '']);
    expect($channel->enabled())->toBeFalse();
    config()->set('yak.channels.drone.token', 'secret');

    expect($channel->enabled())->toBeTrue()
        ->and($channel->name())->toBe('drone')
        ->and($channel->requiredConfig())->toBe(['url', 'token'])
        ->and($channel->ciBuildScanner())->toBeInstanceOf(BuildScanner::class)
        ->and($channel->inputDriver())->toBeNull()
        ->and($channel->notificationDriver())->toBeNull()
        ->and($channel->ciDriver())->toBeNull()
        ->and(array_map(get_class(...), $channel->healthChecks()))->toBe([HealthCheck::class]);
});

it('reports the health of Drone from the signed-in user', function (int $code, HealthStatus $status, string $detail): void {
    config()->set('yak.channels.drone', ['url' => 'https://drone.example/', 'token' => 'secret']);
    Http::fake(['drone.example/api/user' => Http::response(['login' => 'yak-bot'], $code)]);

    $result = (new HealthCheck)->run();

    expect($result->status)->toBe($status)->and($result->detail)->toContain($detail);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret'));
})->with([
    'signed in' => [200, HealthStatus::Ok, 'yak-bot'],
    'token refused' => [401, HealthStatus::Error, '401'],
]);
