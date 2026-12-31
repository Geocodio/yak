<?php

use App\DataTransferObjects\HostReading;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\SandboxServer;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

/** Redis gives this as the reading of runner-1, cut to the range that was asked. */
function redisHoldsReading(mixed $value): void
{
    $connection = Mockery::mock();
    $connection->shouldReceive('getrange')->with('broker:host@runner-1', 0, 4096)
        ->andReturn(is_string($value) ? substr($value, 0, 4097) : $value);
    Redis::shouldReceive('connection')->with('threads-commands')->andReturn($connection);
}

function runnerReadingJson(int $age = 0): string
{
    return json_encode([
        'at' => now()->getTimestamp() - $age, 'memory_total' => 100, 'memory_available' => 40,
        'load1' => 0.5, 'cpu_threads' => 8, 'pool_used' => 25, 'pool_total' => 100,
    ]);
}

function failServerQueries(): void
{
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'sandbox_servers')) {
            throw new RuntimeException('database gone');
        }
    });
}

test('names are the main server, the configured runners and runners with only a row, and are kept for a reading lifetime', function (): void {
    config(['yak.sandbox.servers' => ' Runner 1,local,runner-1, ,runner-1,runner-2 ']);
    SandboxServer::factory()->create(['name' => 'runner-9']);
    DB::table('sandbox_servers')->insert([
        ['name' => 'x; touch y', 'created_at' => now(), 'updated_at' => now()],
        ['name' => "runner-3\n", 'created_at' => now(), 'updated_at' => now()],
    ]);
    Log::shouldReceive('channel')->with('yak')->twice()->andReturnSelf();
    Log::shouldReceive('warning')->twice();
    $servers = app(SandboxServers::class);

    expect($servers->names())->toBe(['local', 'runner-1', 'runner-2', 'runner-9']);

    config(['yak.sandbox.servers' => 'Runner 1,local,runner-4']);
    $this->travel(29)->seconds();
    expect($servers->names())->toBe(['local', 'runner-1', 'runner-2', 'runner-9']);

    $this->travel(2)->seconds();
    expect($servers->names())->toBe(['local', 'runner-4', 'runner-9']);
});

test('a failing query gives the configured names, is reported, and is tried again after a reading lifetime', function (): void {
    Exceptions::fake();
    config(['yak.sandbox.servers' => 'runner-1']);
    failServerQueries();
    $servers = app(SandboxServers::class);

    expect($servers->names())->toBe(['local', 'runner-1'])
        ->and($servers->names())->toBe(['local', 'runner-1']);
    Exceptions::assertReportedCount(1);

    $this->travel(31)->seconds();
    $servers->names();
    Exceptions::assertReportedCount(2);
});

test('a failing query keeps the names known before', function (): void {
    Exceptions::fake();
    SandboxServer::factory()->create(['name' => 'runner-9']);
    $servers = app(SandboxServers::class);
    expect($servers->names())->toBe(['local', 'runner-9']);

    failServerQueries();
    $this->travel(31)->seconds();

    expect($servers->names())->toBe(['local', 'runner-9']);
    Exceptions::assertReportedCount(1);
});

test('a runner answers only while Redis holds a usable reading of at most 30 seconds old', function (Closure $value, bool $isReachable): void {
    redisHoldsReading($value());

    expect(app(SandboxServers::class)->isReachable('runner-1'))->toBe($isReachable);
})->with([
    '29 seconds old' => [fn () => runnerReadingJson(29), true],
    '31 seconds old' => [fn () => runnerReadingJson(31), false],
    '31 seconds ahead' => [fn () => runnerReadingJson(-31), false],
    '4096 bytes' => [fn () => str_pad(runnerReadingJson(), 4096), true],
    '4097 bytes' => [fn () => str_pad(runnerReadingJson(), 4097), false],
    'no key' => [fn () => null, false],
    'not a reading' => [fn () => '{nope', false],
]);

test('a reading is read again each time, and an unreachable runner throws', function (): void {
    redisHoldsReading(runnerReadingJson());
    $servers = app(SandboxServers::class);

    expect($servers->reading('runner-1'))->toBeInstanceOf(HostReading::class)
        ->and($servers->reading('runner-1')->memoryAvailable)->toBe(40);

    $this->travel(31)->seconds();

    expect(fn () => $servers->assertReachable('runner-1'))->toThrow(SandboxServerUnreachable::class, 'The sandbox server runner-1 does not answer.');
});

test('the main server always answers, is never paused and never reads Redis', function (): void {
    Redis::spy();
    $servers = app(SandboxServers::class);

    $servers->assertReachable('local');
    $servers->pause('local');

    expect($servers->reading('local'))->toBeNull()
        ->and($servers->isPaused('local'))->toBeFalse();
    Redis::shouldNotHaveReceived('connection');
});

test('a Redis error makes a runner not answer and is logged once a minute', function (): void {
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('down'));
    Log::shouldReceive('channel')->with('yak')->twice()->andReturnSelf();
    Log::shouldReceive('warning')->twice();
    $servers = app(SandboxServers::class);

    expect($servers->isReachable('runner-1'))->toBeFalse()
        ->and($servers->isReachable('runner-1'))->toBeFalse();

    $this->travel(61)->seconds();

    expect($servers->isReachable('runner-1'))->toBeFalse();
});

test('the table starts with the main server and keeps names unique and the lookups by sandbox indexed', function (): void {
    $local = SandboxServer::query()->where('name', 'local')->sole();

    expect($local->accepts_threads)->toBeTrue()
        ->and($local->accepts_reviews)->toBeTrue()
        ->and($local->state->value)->toBe('active')
        ->and(Schema::hasIndex('threads', ['sandbox_host', 'sandbox_state']))->toBeTrue()
        // An update by container then locks only the threads that share it.
        ->and(Schema::hasIndex('threads', ['sandbox_container']))->toBeTrue()
        ->and(Schema::hasIndex('sandbox_servers', ['name'], 'unique'))->toBeTrue();
});

test('a capacity sample and an eviction without a server belong to the main server', function (): void {
    DB::table('capacity_samples')->insert([
        'recorded_at' => now(), 'awake_count' => 1, 'awake_cap' => 2,
        'memory_total_bytes' => 1, 'memory_used_bytes' => 1, 'cpu_used_ratio' => 0.1,
    ]);
    DB::table('sandbox_evictions')->insert(['reason' => 'awake_cap', 'created_at' => now()]);

    expect(DB::table('capacity_samples')->value('server'))->toBe('local')
        ->and(DB::table('sandbox_evictions')->value('server'))->toBe('local');
});

test('the migration moves a thread with a free host label to the main server', function (): void {
    $thread = Thread::factory()->create(['sandbox_host' => 'my-remote']);
    $other = Thread::factory()->create(['sandbox_host' => null]);

    (require database_path('migrations/2027_01_19_000001_create_sandbox_servers_table.php'))->up();

    expect($thread->fresh()->sandbox_host)->toBe('local')
        ->and($other->fresh()->sandbox_host)->toBeNull();
});
