<?php

use App\Channels\Sentry\HealthCheck as SentryChannelCheck;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

it('reports whether the token can read the organization', function (int $status, HealthStatus $expected, string $detail) {
    configureSentryAlerts();
    Http::fake([SENTRY_API . '/' => Http::response(['name' => 'Acme Org'], $status)]);

    $result = (new SentryChannelCheck)->run();

    expect($result->status)->toBe($expected)
        ->and($result->detail)->toContain($detail);
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token'));
})->with([
    'connected' => [200, HealthStatus::Ok, 'Acme Org'],
    'refused' => [401, HealthStatus::Error, '401'],
]);
