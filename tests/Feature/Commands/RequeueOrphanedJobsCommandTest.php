<?php

use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * A real redis-server behind the queue's own connection, with a key prefix
 * so the command's prefix handling is exercised.
 */
function redisQueueOnLocalServer(): RedisQueue
{
    $redis = startLocalRedis();

    if ($redis === null) {
        test()->markTestSkipped('redis-server is not installed.');
    }

    $GLOBALS['startedRedisServers'][] = $redis;
    config([
        'queue.default' => 'redis',
        'database.redis.options.prefix' => 'yak-test-',
        'database.redis.default.host' => '127.0.0.1',
        'database.redis.default.port' => $redis['port'],
        'database.redis.default.database' => 0,
    ]);
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance('queue');

    /** @var RedisQueue */
    return Queue::connection();
}

afterEach(fn () => stopStartedLocalRedis());

it('hands a job a killed worker still held back to its queue', function () {
    $queue = redisQueueOnLocalServer();
    $queue->pushRaw(json_encode(['uuid' => 'render-1', 'displayName' => 'App\\Jobs\\RenderWalkthroughJob', 'attempts' => 0]), 'yak-render');

    // A worker reserves it and dies: the job stays reserved until retry_after.
    expect($queue->pop('yak-render'))->not->toBeNull()
        ->and($queue->pop('yak-render'))->toBeNull();

    $this->artisan('yak:queue:requeue-orphans')->assertSuccessful();

    $job = $queue->pop('yak-render');

    expect($job)->not->toBeNull()
        ->and($job->uuid())->toBe('render-1')
        ->and($job->attempts())->toBe(2);
});

it('leaves queued jobs that no worker had taken alone', function () {
    $queue = redisQueueOnLocalServer();
    $queue->pushRaw(json_encode(['uuid' => 'waiting', 'attempts' => 0]), 'default');

    $this->artisan('yak:queue:requeue-orphans')->assertSuccessful();

    expect($queue->size('default'))->toBe(1)
        ->and($queue->pop('default')->attempts())->toBe(1);
});

it('does nothing when the queue is not on Redis', function () {
    config(['queue.default' => 'sync']);

    $this->artisan('yak:queue:requeue-orphans')->assertSuccessful();
});
