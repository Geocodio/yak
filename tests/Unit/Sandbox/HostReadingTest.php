<?php

use App\DataTransferObjects\HostReading;

function hostReadingJson(array $override = []): string
{
    return json_encode([...[
        'at' => 1000, 'memory_total' => 100, 'memory_available' => 40,
        'load1' => 0.5, 'cpu_threads' => 8, 'pool_used' => 25, 'pool_total' => 100,
    ], ...$override]);
}

test('a reading carries every number of the host', function (): void {
    $reading = HostReading::fromJson(hostReadingJson());

    expect((array) $reading)->toBe([
        'at' => 1000, 'memoryTotal' => 100, 'memoryAvailable' => 40,
        'load1' => 0.5, 'cpuThreads' => 8, 'poolUsed' => 25, 'poolTotal' => 100,
    ])->and($reading->poolUsedPercent())->toBe(25.0);
});

test('a whole number of load and the largest safe number are read', function (): void {
    $reading = HostReading::fromJson(hostReadingJson(['load1' => 2, 'memory_total' => 2 ** 53, 'at' => 0]));

    expect($reading->load1)->toBe(2.0)
        ->and($reading->memoryTotal)->toBe(2 ** 53)
        ->and($reading->at)->toBe(0);
});

test('text that is not a complete reading in range gives nothing', function (string $json): void {
    expect(HostReading::fromJson($json))->toBeNull();
})->with([
    'empty' => [''],
    'broken' => ['{nope'],
    'a number' => ['5'],
    'fields missing' => ['{"at":1}'],
    'threads as text' => [hostReadingJson(['cpu_threads' => '8'])],
    'time as a fraction' => [hostReadingJson(['at' => 1.5])],
    'load as text' => [hostReadingJson(['load1' => '1'])],
    'pool used as text' => [hostReadingJson(['pool_used' => '1'])],
    'pool total as text' => [hostReadingJson(['pool_total' => '1'])],
    'negative memory' => [hostReadingJson(['memory_available' => -1])],
    'negative threads' => [hostReadingJson(['cpu_threads' => -1])],
    'negative pool' => [hostReadingJson(['pool_total' => -1])],
    'above the largest safe number' => [hostReadingJson(['memory_total' => 2 ** 53 + 1])],
]);

test('a pool without both sizes has no percentage', function (?int $used, ?int $total): void {
    $reading = HostReading::fromJson(hostReadingJson(['pool_used' => $used, 'pool_total' => $total]));

    expect($reading)->not->toBeNull()
        ->and($reading->poolUsedPercent())->toBeNull();
})->with([
    'no sizes' => [null, null],
    'no used size' => [null, 100],
    'no total size' => [25, null],
    'an empty pool' => [0, 0],
]);
