<?php

use App\Services\AppDiskUsage;
use App\Services\SandboxPoolUsage;
use Cbox\Telemetry\Facades\Telemetry as CboxTelemetry;
use Illuminate\Support\Facades\Process;

test('the disk that holds storage is published as used and total bytes', function (): void {
    $telemetry = CboxTelemetry::fake();

    (new AppDiskUsage)->registerGauges();

    $total = (float) disk_total_space(storage_path());
    $used = $telemetry->gaugeValue('yak.app_disk.usage', ['state' => 'used']);

    expect($telemetry->gaugeValue('yak.app_disk.usage', ['state' => 'total']))->toBe($total)
        ->and($used)->toBeGreaterThan(0.0)->toBeLessThanOrEqual($total);
});

test('the sandbox pool is read from incus and published as used and total bytes', function (): void {
    $telemetry = CboxTelemetry::fake();
    Process::fake([
        'incus query /1.0/storage-pools/default/resources*' => Process::result('{"space":{"used":73014444032,"total":107374182400}}'),
    ]);

    (new SandboxPoolUsage)->registerGauges();

    expect((new SandboxPoolUsage)->current())->toBe(['usedBytes' => 73014444032, 'totalBytes' => 107374182400])
        ->and($telemetry->gaugeValue('yak.sandbox_pool.usage', ['state' => 'used']))->toBe(73014444032.0)
        ->and($telemetry->gaugeValue('yak.sandbox_pool.usage', ['state' => 'total']))->toBe(107374182400.0);
});

test('a pool that incus cannot report gives no reading and no gauge', function (string $output, int $exitCode): void {
    $telemetry = CboxTelemetry::fake();
    Process::fake(['incus query*' => Process::result($output, exitCode: $exitCode)]);

    (new SandboxPoolUsage)->registerGauges();

    expect((new SandboxPoolUsage)->current())->toBeNull();
    $telemetry->assertGaugeNotSet('yak.sandbox_pool.usage');
})->with([
    'incus fails' => ['{"space":{"used":1,"total":2}}', 1],
    'no sizes' => ['{}', 0],
    'a pool of size zero' => ['{"space":{"used":0,"total":0}}', 0],
]);
