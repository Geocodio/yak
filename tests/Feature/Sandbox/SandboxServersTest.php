<?php

use App\DataTransferObjects\HostReading;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\SandboxServer;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

function fakeHostReading(array $override = []): string
{
    return json_encode([...[
        'at' => now()->getTimestamp(), 'memory_total' => 100, 'memory_available' => 40,
        'load1' => 0.5, 'cpu_threads' => 8, 'pool_used' => 25, 'pool_total' => 100,
    ], ...$override]);
}

function fakeRedisReturning(mixed $value): void
{
    $connection = Mockery::mock();
    $connection->shouldReceive('getrange')->with('broker:host@runner-1', 0, 4096)
        ->andReturn(is_string($value) ? substr($value, 0, 4097) : $value);
    Redis::shouldReceive('connection')->with('threads-commands')->andReturn($connection);
}

test('names put local first, then the configured runners, then runners that only have a row', function () {
    config(['yak.sandbox.servers' => ' runner-1, ,runner-1,runner-2 ']);
    SandboxServer::factory()->create(['name' => 'runner-9']);

    expect(app(SandboxServers::class)->names())->toBe(['local', 'runner-1', 'runner-2', 'runner-9']);
});

test('invalid names are left out and logged once', function () {
    config(['yak.sandbox.servers' => 'Runner 1,local,runner-1']);
    Log::shouldReceive('channel')->with('yak')->twice()->andReturnSelf();
    Log::shouldReceive('warning')->twice();

    $servers = app(SandboxServers::class);

    expect($servers->names())->toBe(['local', 'runner-1']);
    $this->travel(31)->seconds();
    expect($servers->names())->toBe(['local', 'runner-1']);
});

test('names are kept for the reading lifetime', function () {
    config(['yak.sandbox.servers' => 'runner-1']);
    $servers = app(SandboxServers::class);
    $servers->names();

    config(['yak.sandbox.servers' => 'runner-1,runner-2']);
    expect($servers->names())->toBe(['local', 'runner-1']);

    $this->travel(31)->seconds();
    expect($servers->names())->toBe(['local', 'runner-1', 'runner-2']);
});

test('a reading is reachable until it is older than 30 seconds', function (int $age, bool $reachable) {
    fakeRedisReturning(fakeHostReading(['at' => now()->getTimestamp() - $age]));

    expect(app(SandboxServers::class)->isReachable('runner-1'))->toBe($reachable);
})->with([[29, true], [31, false]]);

test('a reading carries the host numbers and the pool percentage', function () {
    fakeRedisReturning(fakeHostReading());

    $reading = app(SandboxServers::class)->reading('runner-1');

    expect($reading)->toBeInstanceOf(HostReading::class)
        ->and($reading->memoryAvailable)->toBe(40)
        ->and($reading->poolUsedPercent())->toBe(25.0);
});

test('unusable readings are not reachable', function (mixed $value) {
    fakeRedisReturning($value);

    expect(app(SandboxServers::class)->isReachable('runner-1'))->toBeFalse();
})->with([
    'missing' => [null],
    'empty' => [''],
    'longer than 4096 bytes' => [fn () => str_pad(fakeHostReading(), 4097)],
    'broken json' => ['{nope'],
    'not an object' => ['5'],
    'missing field' => [json_encode(['at' => time()])],
    'wrong type' => ['{"at":1,"memory_total":1,"memory_available":1,"load1":1,"cpu_threads":"8","pool_used":null,"pool_total":null}'],
]);

test('a reading of 4096 bytes is still read', function () {
    fakeRedisReturning(str_pad(fakeHostReading(), 4096));

    expect(app(SandboxServers::class)->isReachable('runner-1'))->toBeTrue();
});

test('pool sizes may be null', function () {
    $reading = HostReading::fromJson(fakeHostReading(['pool_used' => null, 'pool_total' => null]));

    expect($reading)->not->toBeNull()->and($reading->poolUsedPercent())->toBeNull();
});

test('local is always reachable and never reads Redis', function () {
    Redis::spy();

    app(SandboxServers::class)->assertReachable('local');

    Redis::shouldNotHaveReceived('connection');
});

test('a runner that does not answer throws', function () {
    fakeRedisReturning(null);

    app(SandboxServers::class)->assertReachable('runner-1');
})->throws(SandboxServerUnreachable::class, 'The sandbox server runner-1 does not answer.');

test('a Redis error makes a runner not reachable and is logged once', function () {
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('down'));
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once();

    $servers = app(SandboxServers::class);

    expect($servers->isReachable('runner-1'))->toBeFalse()
        ->and($servers->isReachable('runner-1'))->toBeFalse();
});

test('a failing query gives the configured names, reports, and asks again only after the reading lifetime', function () {
    Exceptions::fake();
    config(['yak.sandbox.servers' => 'runner-1']);
    Schema::drop('sandbox_servers');

    $servers = app(SandboxServers::class);

    expect($servers->names())->toBe(['local', 'runner-1']);
    expect($servers->names())->toBe(['local', 'runner-1']);
    Exceptions::assertReportedCount(1);
});

test('a failing query keeps the names known before', function () {
    Exceptions::fake();
    SandboxServer::factory()->create(['name' => 'runner-9']);
    $servers = app(SandboxServers::class);
    expect($servers->names())->toBe(['local', 'runner-9']);

    Schema::drop('sandbox_servers');
    $this->travel(31)->seconds();

    expect($servers->names())->toBe(['local', 'runner-9']);
    Exceptions::assertReportedCount(1);
});

test('row names that are not valid server names are left out', function () {
    DB::table('sandbox_servers')->insert([
        ['name' => 'x; touch y', 'created_at' => now(), 'updated_at' => now()],
        ['name' => "runner-2\n", 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'runner-3', 'created_at' => now(), 'updated_at' => now()],
    ]);

    expect(app(SandboxServers::class)->names())->toBe(['local', 'runner-3']);
});

test('a reading from the future is not reachable', function () {
    fakeRedisReturning(fakeHostReading(['at' => now()->getTimestamp() + 31]));

    expect(app(SandboxServers::class)->isReachable('runner-1'))->toBeFalse();
});
