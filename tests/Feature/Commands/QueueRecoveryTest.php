<?php

use App\Services\QueuedJobLocator;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

describe('on Redis', function () {
    afterEach(fn () => stopStartedLocalRedis());

    it('hands a job that a killed worker held back to its queue and leaves waiting jobs', function () {
        $queue = redisQueueOnLocalServer();
        $queue->pushRaw(json_encode(['uuid' => 'render-1', 'displayName' => 'App\\Jobs\\RenderWalkthroughJob', 'attempts' => 0]), 'yak-render');
        $queue->pushRaw(json_encode(['uuid' => 'waiting', 'attempts' => 0]), 'default');
        expect($queue->pop('yak-render'))->not->toBeNull()
            ->and($queue->pop('yak-render'))->toBeNull();

        $this->artisan('yak:queue:requeue-orphans')->expectsOutputToContain('Requeued 1 job(s)')->assertSuccessful();

        $job = $queue->pop('yak-render');
        expect($job?->uuid())->toBe('render-1')
            ->and($job->attempts())->toBe(2)
            ->and($queue->size('default'))->toBe(1)
            ->and($queue->pop('default')->attempts())->toBe(1);
    });
});

it('requeues nothing when the queue is not on Redis', function () {
    config(['queue.default' => 'sync']);

    $this->artisan('yak:queue:requeue-orphans')->doesntExpectOutputToContain('Requeued')->assertSuccessful();
});

function databaseJobRow(string $queue, string $payload, int $attempts = 0): array
{
    return ['queue' => $queue, 'payload' => $payload, 'attempts' => $attempts, 'reserved_at' => $attempts ? now()->getTimestamp() : null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()];
}

it('moves every job left on the database queue to Redis and skips an unreadable one', function () {
    Queue::fake();
    DB::table('jobs')->insert([
        databaseJobRow('yak-claude', 'not json'),
        databaseJobRow('yak-claude', json_encode(['uuid' => 'pending-1', 'attempts' => 0])),
        databaseJobRow('default', json_encode(['uuid' => 'reserved-1', 'attempts' => 0]), attempts: 1),
    ]);

    $this->artisan('yak:queue:move-database-jobs')
        ->expectsOutputToContain('its payload is not JSON')
        ->expectsOutputToContain('Moved 2 job(s)')
        ->assertSuccessful();

    $pushes = collect(Queue::rawPushes());
    expect(DB::table('jobs')->pluck('payload')->all())->toBe(['not json'])
        ->and($pushes)->toHaveCount(2)
        ->and(json_decode($pushes->firstWhere('queue', 'yak-claude')['payload'], true))->toBe(['uuid' => 'pending-1', 'attempts' => 0])
        ->and(json_decode($pushes->firstWhere('queue', 'default')['payload'], true))->toBe(['uuid' => 'reserved-1', 'attempts' => 1]);

    // Nothing is left to move but the unreadable row.
    $this->artisan('yak:queue:move-database-jobs')->expectsOutputToContain('Moved 0 job(s)')->assertSuccessful();
    expect(Queue::rawPushes())->toHaveCount(2);
});

it('finds a queued job by its id on the database driver, in its own queue only', function () {
    config(['queue.default' => 'database']);
    DB::table('jobs')->insert(databaseJobRow('yak-claude', json_encode(['uuid' => 'abc-123'])));
    $locator = new QueuedJobLocator;

    expect($locator->contains('yak-claude', 'abc-123'))->toBeTrue()
        ->and($locator->contains('yak-claude', 'missing'))->toBeFalse()
        ->and($locator->contains('default', 'abc-123'))->toBeFalse();
});

it('finds pending, delayed and reserved jobs on the Redis driver', function (string $listedIn) {
    config(['queue.default' => 'redis']);
    $payload = json_encode(['uuid' => 'abc-123']);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('lrange')->with('queues:yak-claude', 0, -1)->andReturn($listedIn === 'pending' ? [$payload] : []);
    $connection->shouldReceive('zrange')->with('queues:yak-claude:delayed', 0, -1)->andReturn($listedIn === 'delayed' ? [$payload] : []);
    $connection->shouldReceive('zrange')->with('queues:yak-claude:reserved', 0, -1)->andReturn($listedIn === 'reserved' ? [$payload] : []);
    Redis::shouldReceive('connection')->andReturn($connection);
    $locator = new QueuedJobLocator;

    expect($locator->contains('yak-claude', 'abc-123'))->toBeTrue()
        ->and($locator->contains('yak-claude', 'missing'))->toBeFalse();
})->with(['pending', 'delayed', 'reserved']);

it('finds nothing on a driver it cannot search', function () {
    config(['queue.default' => 'sync']);

    expect((new QueuedJobLocator)->contains('yak-claude', 'abc-123'))->toBeFalse();
});
