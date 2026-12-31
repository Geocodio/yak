<?php

use App\DataTransferObjects\StreamEntry;
use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\DeltaBatcher;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;

/** Claims an entry another consumer left pending past the idle time, as RedisBrokerStreams does with XAUTOCLAIM. */
class ThreadTurnsClaimingStreams extends FakeBrokerStreams
{
    private const IDLE_SECONDS = 60;

    /** @var array<string, array{consumer: string, at: int}> */
    private array $claims = [];

    /** @var array<string, true> */
    private array $done = [];

    public function read(array $channels, string $consumer, int $blockMilliseconds, int $count): array
    {
        $mine = $fresh = [];

        foreach ($channels as $channel) {
            foreach ($this->outbound($channel) as $entry) {
                $key = $channel . '|' . $entry->id;
                $claim = $this->claims[$key] ?? null;

                if (isset($this->done[$key])) {
                    continue;
                }

                if ($claim === null) {
                    $fresh[] = $entry;
                } elseif ($claim['consumer'] === $consumer || now()->timestamp - $claim['at'] >= self::IDLE_SECONDS) {
                    $mine[] = $entry;
                }
            }
        }

        $entries = array_slice($mine !== [] ? $mine : $fresh, 0, $count);

        foreach ($entries as $entry) {
            $this->claims[$entry->channel . '|' . $entry->id] = ['consumer' => $consumer, 'at' => now()->timestamp];
        }

        return $entries;
    }

    public function ack(StreamEntry $entry): void
    {
        $this->done[$entry->channel . '|' . $entry->id] = true;
        parent::ack($entry);
    }
}

function threadTurnsStreamedThread(): Thread
{
    $thread = Thread::factory()->create();
    $thread->forceFill(['runner_generation' => 1])->save();
    app(BrokerStreams::class)->register('threads:' . $thread->id);

    return $thread;
}

function threadTurnsEntry(Thread $thread, int $sequence, string $type): StreamEntry
{
    return app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, $sequence, ['type' => $type]);
}

/** @return list<StreamEntry> what this process left unacknowledged */
function threadTurnsPending(Thread $thread): array
{
    return app(BrokerStreams::class)->read(['threads:' . $thread->id], gethostname() . '-' . getmypid(), 0, 10);
}

/** @param Closure(StreamEntry): void $handle */
function threadTurnsFakeDriver(Closure $handle): MockInterface
{
    $driver = Mockery::mock(ThreadDriver::class);
    $driver->shouldReceive('handle')->andReturnUsing($handle);
    $driver->shouldReceive('tick');
    app()->instance(ThreadDriver::class, $driver);

    return $driver;
}

it('handles an entry once and acknowledges it', function (): void {
    Event::fake([ThreadActivity::class]);
    $thread = threadTurnsStreamedThread();
    threadTurnsEntry($thread, 1, 'assistant');

    $this->artisan('yak:thread-drivers --once')->assertSuccessful();
    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    Event::assertDispatchedTimes(ThreadActivity::class, 1);
    expect(app(BrokerStreams::class)->read(['threads:' . $thread->id], 'other', 0, 10))->toBe([]);
});

it('retries a failing entry, then fails its turn, dead letters it and goes on', function (): void {
    $streams = app(BrokerStreams::class);
    $thread = threadTurnsStreamedThread();
    $bad = threadTurnsEntry($thread, 1, 'bad');
    $good = threadTurnsEntry($thread, 2, 'good');
    $handled = $failed = [];
    $driver = threadTurnsFakeDriver(function (StreamEntry $entry) use ($bad, &$handled): void {
        $entry->id === $bad->id ? throw new RuntimeException('boom') : $handled[] = $entry->id;
    });
    $driver->shouldReceive('failTurnOf')->once()->andReturnUsing(function (StreamEntry $entry) use (&$failed): void {
        $failed[] = $entry->id;
    });
    $driver->shouldReceive('trimAfterAck');

    foreach (range(1, 3) as $pass) {
        $this->artisan('yak:thread-drivers --once')->assertSuccessful();
    }

    expect($handled)->toBe([$good->id])
        ->and($failed)->toBe([$bad->id])
        ->and($streams->deadLetters('threads:' . $thread->id))->toHaveCount(1)
        ->and($streams->deadLetters('threads:' . $thread->id)[0]['reason'])->toBe('boom');
});

it('holds back only the channel of a failing entry, in order, and trims nothing of it', function (): void {
    $blocked = threadTurnsStreamedThread();
    $healthy = threadTurnsStreamedThread();
    $first = threadTurnsEntry($blocked, 1, 'a');
    $second = threadTurnsEntry($blocked, 2, 'b');
    $other = threadTurnsEntry($healthy, 1, 'c');
    $handled = $trimmed = [];
    $isFailing = true;
    $driver = threadTurnsFakeDriver(function (StreamEntry $entry) use ($first, &$handled, &$isFailing): void {
        $entry->id === $first->id && $entry->channel === $first->channel && $isFailing ? throw new RuntimeException('boom') : $handled[] = $entry->channel . '|' . $entry->id;
    });
    $driver->shouldReceive('trimAfterAck')->andReturnUsing(function (StreamEntry $entry) use (&$trimmed): void {
        $trimmed[] = $entry->channel . '|' . $entry->id;
    });

    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    expect($handled)->toBe([$other->channel . '|' . $other->id])
        ->and($trimmed)->toBe($handled)
        ->and(threadTurnsPending($blocked))->toHaveCount(2)
        ->and(app(BrokerStreams::class)->read(['threads:' . $healthy->id], 'other', 0, 10))->toBe([]);

    $isFailing = false;
    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    expect(array_slice($handled, 1))->toBe([$first->channel . '|' . $first->id, $second->channel . '|' . $second->id])
        ->and(threadTurnsPending($blocked))->toBe([]);
});

it('flushes a due batch without another line arriving', function (): void {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = Thread::factory()->create();
    app(DeltaBatcher::class)->add($thread->id, 'm1', 0, 'text', 'hello', (now()->getTimestampMs() / 1000) - 1);

    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'delta' && $event->data['text'] === 'hello');
});

/** @return array{0: ThreadTurnsClaimingStreams, 1: Thread, 2: StreamEntry} an entry that a consumer read and then died */
function threadTurnsAbandonedEntry(): array
{
    $streams = new ThreadTurnsClaimingStreams;
    app()->instance(BrokerStreams::class, $streams);
    $thread = threadTurnsStreamedThread();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => 'running']);
    $entry = $streams->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'assistant', 'message' => ['content' => [
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => 'ls']],
    ]]]);
    $streams->read(['threads:' . $thread->id], 'dead-host-1', 0, 10);

    return [$streams, $thread, $entry];
}

it('claims an abandoned entry only once it is idle, and handles it exactly once', function (): void {
    Event::fake([ThreadActivity::class]);
    [$streams, $thread] = threadTurnsAbandonedEntry();

    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    Event::assertNotDispatched(ThreadActivity::class);
    expect(TaskLog::query()->count())->toBe(0);

    $this->travel(2)->minutes();
    $this->artisan('yak:thread-drivers --once')->assertSuccessful();
    $logCount = TaskLog::query()->count();
    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    expect($logCount)->toBeGreaterThan(0)
        ->and(TaskLog::query()->count())->toBe($logCount)
        ->and($streams->read(['threads:' . $thread->id], 'third', 0, 10))->toBe([]);
    Event::assertDispatchedTimes(ThreadActivity::class, 1);
});

it('only acknowledges a claimed entry that the dead consumer already applied', function (): void {
    Event::fake([ThreadActivity::class]);
    [$streams, $thread, $entry] = threadTurnsAbandonedEntry();
    app(ThreadDriver::class)->handle($entry);
    $logCount = TaskLog::query()->count();

    $this->travel(2)->minutes();
    $this->artisan('yak:thread-drivers --once')->assertSuccessful();

    expect(TaskLog::query()->count())->toBe($logCount)
        ->and($streams->read(['threads:' . $thread->id], 'third', 0, 10))->toBe([]);
    Event::assertDispatchedTimes(ThreadActivity::class, 1);
});
