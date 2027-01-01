<?php

use App\DataTransferObjects\PreviewManifest;

it('falls back to the config defaults for missing fields', function (?array $data) {
    config()->set('yak.deployments.default_port', 81);
    config()->set('yak.deployments.default_health_probe_path', '/ready');
    config()->set('yak.deployments.default_wake_timeout_seconds', 121);
    config()->set('yak.deployments.default_cold_start_timeout_seconds', 61);
    config()->set('yak.deployments.default_checkout_refresh_timeout_seconds', 62);
    config()->set('yak.deployments.default_health_probe_timeout_seconds', 31);

    expect(PreviewManifest::fromArray($data)->toArray())->toBe([
        'port' => 81, 'health_probe_path' => '/ready', 'cold_start' => $data['cold_start'] ?? '', 'checkout_refresh' => '',
        'wake_timeout_seconds' => 121, 'cold_start_timeout_seconds' => 61, 'checkout_refresh_timeout_seconds' => 62, 'health_probe_timeout_seconds' => 31,
    ]);
})->with([
    'only a cold start' => [['cold_start' => 'docker compose up -d']],
    'null' => [null],
    'empty' => [[]],
]);
