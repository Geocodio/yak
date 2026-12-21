<?php

use App\Events\RemoteDataChanged;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\SerializableClosure\SerializableClosure;

function readChecks(int $fresh = 60): array
{
    return RemoteRead::read('checks:1', $fresh, static fn () => ['ok' => true], RemoteAudience::forUser(1, ['checks']));
}

function checksJob(Closure $fetch): RefreshRemoteReadJob
{
    return new RefreshRemoteReadJob('checks:1', new SerializableClosure($fetch), RemoteAudience::forUser(1, ['checks']));
}

beforeEach(function (): void {
    Cache::flush();
});

it('answers loading and queues one refresh when nothing is cached', function (): void {
    Queue::fake();

    $first = readChecks();
    readChecks();

    expect($first)->toBe(['state' => 'loading', 'data' => null, 'updatedAt' => null, 'error' => null]);
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
});

it('answers ready without a refresh while the copy is fresh', function (): void {
    Queue::fake();
    RemoteRead::put('checks:1', ['a']);

    $fetched = readChecks();

    expect($fetched['state'])->toBe('ready')->and($fetched['data'])->toBe(['a'])->and($fetched['updatedAt'])->not->toBeNull();
    Queue::assertNothingPushed();
});

it('refreshes a stale copy and shows the refreshing hint only past 30 seconds', function (): void {
    Queue::fake();
    RemoteRead::put('checks:1', ['a']);

    $this->travel(20)->seconds();
    expect(readChecks(10)['state'])->toBe('ready');
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);

    Cache::flush();
    RemoteRead::put('checks:1', ['a']);
    $this->travel(40)->seconds();
    expect(readChecks(10)['state'])->toBe('refreshing');
});

it('stores the fetched data, clears the flag and tells the audience when the job runs', function (): void {
    Event::fake([RemoteDataChanged::class]);

    readChecks();
    dispatch_sync(checksJob(static fn () => ['ok' => true]));

    expect(readChecks())->toMatchArray(['state' => 'ready', 'data' => ['ok' => true]]);
    expect(Cache::has('remote-read:refreshing:checks:1'))->toBeFalse();
    Event::assertDispatched(RemoteDataChanged::class, fn ($event) => $event->channel === 'user.1' && $event->props === ['checks']);
});

it('keeps the last good data, reports unreachable and retries at most once a minute', function (): void {
    Event::fake([RemoteDataChanged::class]);
    RemoteRead::put('checks:1', ['old']);
    $this->travel(5)->minutes();

    dispatch_sync(checksJob(static fn () => throw new RuntimeException("boom https://api.github.com/x?token=secret\nsecond line")));

    Queue::fake();
    $fetched = readChecks();
    expect($fetched['state'])->toBe('unreachable')->and($fetched['data'])->toBe(['old'])
        ->and($fetched['error'])->toBe('The read failed.')->not->toContain('secret');
    Queue::assertNothingPushed();

    $this->travel(61)->seconds();
    readChecks();
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
    Event::assertDispatched(RemoteDataChanged::class);
});

it('forgets a key', function (): void {
    RemoteRead::put('checks:1', ['a']);
    RemoteRead::forget('checks:1');
    Queue::fake();

    expect(readChecks()['state'])->toBe('loading');
});

it('authorizes the user and repository channels', function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $user = User::factory()->create();
    $other = User::factory()->create();
    $repository = Repository::factory()->create();
    $auth = fn (string $channel) => $this->actingAs($user)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"])->getStatusCode();

    expect($auth("user.{$user->id}"))->toBe(200)
        ->and($auth("user.{$other->id}"))->toBe(403)
        ->and($auth("repository.{$repository->id}"))->toBe(200)
        ->and($auth('repository.999999'))->toBe(403);
});

it('bumps the thread page revision for a thread audience', function (): void {
    $thread = Thread::factory()->create();

    RemoteAudience::forThread($thread)->notify();

    expect($thread->fresh()->page_revision)->toBe($thread->page_revision + 1);
});

it('invalidates a read so it refreshes and keeps its data', function (): void {
    Queue::fake();
    $audience = RemoteAudience::forUser(1);
    RemoteRead::put('invalidate-key', ['a' => 1]);

    RemoteRead::invalidate('invalidate-key');
    $read = RemoteRead::read('invalidate-key', 60, static fn () => ['a' => 2], $audience);

    expect($read['state'])->toBe('refreshing')->and($read['data'])->toBe(['a' => 1]);
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('peeks at the copy without queueing a refresh', function (): void {
    Queue::fake();

    expect(RemoteRead::peek('checks:1', 60))->toBeNull();

    RemoteRead::put('checks:1', ['ok' => true]);
    expect(RemoteRead::peek('checks:1', 60))->toMatchArray(['state' => 'ready', 'data' => ['ok' => true]]);

    $this->travel(61)->seconds();
    expect(RemoteRead::peek('checks:1', 60))->toBeNull();

    RemoteRead::putFailure('checks:1', 'down');
    expect(RemoteRead::peek('checks:1', 60))->toMatchArray(['state' => 'unreachable']);

    $this->travel(RemoteRead::RETRY_SECONDS)->seconds();
    expect(RemoteRead::peek('checks:1', 60))->toBeNull();
    Queue::assertNothingPushed();
});

it('keeps the last good data on screen when a retry forces a fresh read, and starts from loading when there is none', function (): void {
    Queue::fake();
    RemoteRead::put('checks:1', ['ok' => true]);
    RemoteRead::putFailure('checks:1', 'down');
    $unreachable = readChecks();

    RemoteRead::retry('checks:1', $unreachable);
    $retried = readChecks();

    expect($retried)->toMatchArray(['state' => 'refreshing', 'data' => ['ok' => true]]);
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);

    RemoteRead::forget('checks:1');
    RemoteRead::putFailure('checks:1', 'down');
    $none = readChecks();
    RemoteRead::retry('checks:1', $none);

    expect(readChecks())->toMatchArray(['state' => 'loading', 'data' => null]);
});

it('still queues its own refresh while a job outside it marked the key as being refreshed', function (): void {
    Queue::fake();
    RemoteRead::markRefreshing('checks:1');

    readChecks();

    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
});
