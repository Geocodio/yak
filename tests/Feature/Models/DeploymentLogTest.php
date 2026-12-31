<?php

use App\Models\BranchDeployment;
use App\Models\DeploymentLog;

it('records a log entry with its phase and metadata, which is empty when left out', function () {
    $deployment = BranchDeployment::factory()->create();

    DeploymentLog::record(deployment: $deployment, level: 'info', phase: 'refresh', message: "docker compose build\n... succeeded", metadata: ['exit_code' => 0, 'duration_ms' => 1234]);
    DeploymentLog::record($deployment, 'error', 'cold_start', 'boom');

    [$first, $second] = DeploymentLog::query()->where('branch_deployment_id', $deployment->id)->orderBy('id')->get()->all();

    expect($first->level)->toBe('info')
        ->and($first->phase)->toBe('refresh')
        ->and($first->message)->toContain('docker compose build')
        ->and($first->metadata)->toMatchArray(['exit_code' => 0, 'duration_ms' => 1234])
        ->and($second->level)->toBe('error')
        ->and($second->metadata)->toBeNull();
});
