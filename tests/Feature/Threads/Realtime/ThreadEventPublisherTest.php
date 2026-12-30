<?php

use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/RealtimeRedis.php';

beforeEach(fn () => app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow));

it('numbers the events of each thread, stores all but the live ones and broadcasts each once', function () {
    Event::fake([ThreadEventBroadcast::class]);
    [$first, $second] = Thread::factory()->count(2)->create();
    $publisher = app(ThreadEventPublisher::class);

    $sequences = [
        $publisher->append($first->id, 'entry', ['role' => 'user'])['sequence'],
        $publisher->append($second->id, 'entry', ['role' => 'user'])['sequence'],
        $publisher->append($first->id, 'delta', ['text' => 'hi'], isStored: false)['sequence'],
        $publisher->append($first->id, 'entry', ['role' => 'user'])['sequence'],
    ];

    expect($sequences)->toBe([1, 1, 2, 3])
        ->and(DB::table('thread_events')->where('thread_id', $first->id)->orderBy('sequence')->pluck('sequence')->all())->toBe([1, 3])
        ->and($first->refresh()->event_sequence)->toBe(3)
        ->and(array_column(app(ThreadEventWindow::class)->since($first->id, 0, 10)['events'], 'type'))->toBe(['entry', 'delta', 'entry']);
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 4);
});

it('records on a thread another connection moved on after this transaction first read', function () {
    $thread = Thread::factory()->create();
    DB::commit();

    try {
        DB::transaction(function () use ($thread): void {
            DB::table('users')->count();

            $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
                . 'DB::table("threads")->where("id", ' . $thread->id . ')->update(["event_sequence" => 5]);';
            Process::path(base_path())->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->run([PHP_BINARY, '-r', $code])->throw();

            expect(app(ThreadEventPublisher::class)->record($thread->id, 'entry', ['role' => 'user'])['sequence'])->toBe(6);
        });
    } finally {
        DB::table('thread_events')->where('thread_id', $thread->id)->delete();
        $thread->delete();
    }
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'mariadb', 'needs a second MariaDB connection');

it('publishes nothing of a transaction that rolled back', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = Thread::factory()->create();
    $publisher = app(ThreadEventPublisher::class);

    try {
        DB::transaction(function () use ($publisher, $thread) {
            $publisher->record($thread->id, 'entry', ['role' => 'user']);

            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    $publisher->flush();

    Event::assertNotDispatched(ThreadEventBroadcast::class);
    expect(DB::table('thread_events')->count())->toBe(0)
        ->and(app(ThreadEventWindow::class)->since($thread->id, 0, 10))->toBeNull();
});

it('reports and survives a failed broadcast and a failed window', function () {
    Exceptions::fake();
    Event::listen(ThreadEventBroadcast::class, fn () => throw new RuntimeException('reverb down'));
    app()->instance(ThreadEventWindow::class, new class extends InMemoryThreadEventWindow
    {
        public function push(int $threadId, int $sequence, string $type, array $data, CarbonImmutable $at): void
        {
            throw new RuntimeException('redis down');
        }
    });
    $thread = Thread::factory()->create();

    $event = app(ThreadEventPublisher::class)->append($thread->id, 'entry', ['role' => 'user']);

    expect($event['sequence'])->toBe(1)
        ->and(DB::table('thread_events')->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'redis down');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'reverb down');
});

it('records the thread state without personal data and adds the show key only when asked', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = Thread::factory()->create();
    $publisher = app(ThreadEventPublisher::class);
    $state = ['status' => 'open', 'sandboxState' => 'none', 'runnerState' => 'none', 'blockedReason' => null, 'pullRequestOpening' => null, 'ownerSide' => 'yak'];

    DB::enableQueryLog();
    $without = $publisher->appendThreadState($thread->id);
    $queriesWithout = count(DB::getQueryLog());
    DB::flushQueryLog();
    $with = $publisher->appendThreadState($thread->id, withShowKey: true);

    expect($without['type'])->toBe('thread')
        ->and($without['data'])->toBe($state)
        ->and(array_diff_key($with['data'], ['showKey' => true]))->toBe($state)
        ->and($with['data']['showKey'])->toBeString()->toHaveLength(12)
        ->and($queriesWithout)->toBeLessThan(count(DB::getQueryLog()));
});

it('keeps a window in Redis that drops old events and answers only for a range it still covers', function () {
    useThrowawayRedis();
    $window = new ThreadEventWindow;
    $push = fn (int $sequence) => $window->push(7, $sequence, 'entry', ['n' => $sequence], now()->toImmutable());
    $sequences = fn (int $after, int $limit = 10): ?array => ($found = $window->since(7, $after, $limit)) === null ? null : array_column($found['events'], 'sequence');

    expect($window->since(7, 0, 10))->toBeNull();

    $push(1);
    $push(2);
    $push(3);

    expect($sequences(0))->toBe([1, 2, 3])
        ->and($sequences(1, 1))->toBe([2])
        ->and($window->since(7, 1, 1)['newestSequence'])->toBe(3)
        ->and(Redis::connection('thread-window')->client()->ttl(config('yak.threads.realtime_key_prefix') . 'thread-events:7'))->toBeGreaterThan(590)->toBeLessThanOrEqual(600);

    $this->travel(10)->minutes();
    $push(4);

    expect($sequences(0))->toBe([1, 2, 3, 4]);

    $this->travel(1)->seconds();
    $push(5);

    expect($sequences(0))->toBeNull()
        ->and($sequences(2))->toBeNull()
        ->and($sequences(3))->toBe([4, 5]);

    $window->forget(7);

    expect($sequences(3))->toBeNull();
})->after(fn () => stopThrowawayRedis());
