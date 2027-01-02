<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadShareMode;
use App\Jobs\Push\DeleteLiveActivityChannelJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\Apns\ApnsClient;
use App\Services\Push\Apns\ApnsConfig;
use App\Services\Push\Apns\ApnsProviderToken;
use App\Services\Push\LiveActivities\LiveActivityChannels;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadSharing;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

function channelPath(Thread $thread): string
{
    return appThreadPath($thread, '/live-activity-channel');
}

function channelWorld(): array
{
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner, ['title' => 'Retry failed uploads', 'repo' => 'example/web']);

    return [$owner, $thread, phoneHeadersFor($owner)];
}

function stubChannelLock(Closure $block): void
{
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andReturnUsing($block);
    Cache::partialMock()->shouldReceive('lock')->andReturn($lock);
}

/** Apple's channel API answers what `$this->apple` says, and creates the channel by default. */
function fakeChannelApi(): void
{
    test()->apple = null;
    fakeApns(['api-manage-broadcast.push.apple.com:2196/*' => fn (Request $request) => test()->apple !== null
        ? (test()->apple)()
        : ($request->method() === 'DELETE' ? Http::response('', 204) : Http::response('', 201, ['apns-channel-id' => 'dGVzdC1jaGFubmVs']))]);
}

beforeEach(function () {
    fakeChannelApi();
    [$this->owner, $this->thread, $this->headers] = channelWorld();
});

it('creates the channel once and stores it before answering', function () {
    $response = $this->postJson(channelPath($this->thread), [], $this->headers)->assertOk()->assertExactJson(['channel' => 'dGVzdC1jaGFubmVs']);

    ContractFixture::assertMatches('app', 'thread-live-activity-channel', $response->json());
    expect($this->thread->fresh()->live_activity_channel)->toBe('dGVzdC1jaGFubmVs');

    $this->postJson(channelPath($this->thread), [], $this->headers)->assertOk()->assertExactJson(['channel' => 'dGVzdC1jaGFubmVs']);
    expect(apnsRequests('/channels'))->toHaveCount(1);
});

it('waits for another request that creates the channel', function () {
    $lock = null;
    stubChannelLock(function (int $seconds, Closure $callback) use (&$lock) {
        return $lock($callback);
    });

    $lock = fn () => throw new LockTimeoutException;
    $this->postJson(channelPath($this->thread), [], $this->headers)->assertStatus(503)->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still setting up live updates for this thread. Try again in a moment.');

    $lock = function (Closure $callback) {
        Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['live_activity_channel' => 'other-channel']);

        return $callback();
    };
    $this->postJson(channelPath($this->thread), [], $this->headers)->assertOk()->assertExactJson(['channel' => 'other-channel']);
    expect(apnsRequests('/channels'))->toBeEmpty();
});

it('says what went wrong when Apple gives no channel', function () {
    $answers = [
        'slow' => [fn () => throw new ConnectionException('cURL error 28'), 503, 'Apple did not answer in time. Try again in a minute.'],
        'no channels left' => [fn () => Http::response(['reason' => 'TooManyChannels'], 429), 503, 'This Yak has used up its live update channels for now. Try again later.'],
        'setup problem' => [fn () => Http::response(['reason' => 'BroadcastFeatureNotEnabled'], 400), 409, null],
    ];

    foreach ($answers as $case => [$apple, $status, $message]) {
        $this->apple = $apple;
        $response = $this->postJson(channelPath($this->thread), [], $this->headers);

        expect($response->status())->toBe($status, $case);
        $message === null
            ? $response->assertJsonPath('error', 'push_rejected')->assertJsonPath('details.reason', 'BroadcastFeatureNotEnabled')
            : $response->assertJsonPath('message', $message);
    }

    expect($this->thread->fresh()->live_activity_channel)->toBeNull();
});

it('answers 503 after a provider token renewal without a second creation', function () {
    $this->apple = fn () => Http::response(['reason' => 'ExpiredProviderToken'], 403);
    $cacheKey = 'apns:provider-token:ABC123DEFG';
    $rejectedToken = app(ApnsProviderToken::class)->current();
    expect(Cache::get($cacheKey))->toBe($rejectedToken);
    $this->travel(1)->second();

    $this->postJson(channelPath($this->thread), [], $this->headers)->assertStatus(503)->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Apple did not answer in time. Try again in a minute.');

    expect(apnsRequests('/channels'))->toHaveCount(1)
        ->and($this->thread->fresh()->live_activity_channel)->toBeNull()
        ->and(Cache::get($cacheKey))->not->toBe($rejectedToken);

    $this->apple = null;
    $this->postJson(channelPath($this->thread), [], $this->headers)->assertOk()->assertExactJson(['channel' => 'dGVzdC1jaGFubmVs']);
});

it('refuses without a key and for a closed thread', function () {
    $keyPath = config('yak.apns.key_path');
    config(['yak.apns.key_path' => '']);

    $response = $this->postJson(channelPath($this->thread), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'push_unavailable');
    ContractFixture::assertMatches('app', 'error-push-unavailable', $response->json());

    config(['yak.apns.key_path' => $keyPath]);
    $this->thread->forceFill(['closed_at' => now()])->save();
    $this->postJson(channelPath($this->thread), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    Http::assertNothingSent();
});

it('lets a share recipient watch', function () {
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$recipient->id]);

    $headers = phoneHeadersFor($recipient);
    $this->postJson(channelPath($this->thread), [], $headers)->assertOk()->assertJsonPath('channel', 'dGVzdC1jaGFubmVs');

    // The route asks the thread rules itself, not only the query that finds the thread.
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canSee')->andReturnFalse());
    $this->postJson(channelPath($this->thread), [], $headers)->assertNotFound();
});

it('answers a stranger exactly like a missing thread, with and without a key', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'example/web', 'github_full_name' => 'example/web']), RepositoryPermission::Write, $this->owner);
    $teamThread = Thread::factory()->create(['repo' => 'example/web', 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id]);
    $headers = phoneHeadersFor(User::factory()->create());

    foreach (['with a key', 'without a key'] as $case) {
        $missing = $this->postJson('/api/app/v1/threads/zzzzzzzz/live-activity-channel', [], $headers)->assertNotFound()->getContent();

        foreach ([$this->thread->public_id, $this->thread->id, $teamThread->public_id] as $key) {
            expect($this->postJson("/api/app/v1/threads/{$key}/live-activity-channel", [], $headers)->getContent())->toBe($missing, "{$case}: {$key}");
        }

        config(['yak.apns.key_path' => '']);
    }

    expect(apnsRequests('/channels'))->toBeEmpty();
});

it('deletes a channel and clears the column, and keeps a newer one', function () {
    $this->thread->forceFill(['live_activity_channel' => 'dGVzdC1jaGFubmVs'])->save();
    app(LiveActivityChannels::class)->deleteLater($this->thread);

    expect($this->thread->fresh()->live_activity_channel)->toBeNull()
        ->and(apnsRequests('/channels')[0]->method())->toBe('DELETE');

    $this->thread->forceFill(['live_activity_channel' => 'newer-channel'])->save();
    DeleteLiveActivityChannelJob::dispatchSync($this->thread->id, 'dGVzdC1jaGFubmVs');

    expect($this->thread->fresh()->live_activity_channel)->toBe('newer-channel');
});

it('reports a refusal to delete without the channel id, and retries when Apple is down', function () {
    Exceptions::fake();
    $this->thread->forceFill(['live_activity_channel' => 'dGVzdC1jaGFubmVs'])->save();
    $this->apple = fn () => Http::response(['reason' => 'BadChannelId'], 400);

    DeleteLiveActivityChannelJob::dispatchSync($this->thread->id, 'dGVzdC1jaGFubmVs');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'APNs refused to delete a live activity channel: status 400, reason BadChannelId.');
    expect($this->thread->fresh()->live_activity_channel)->toBe('dGVzdC1jaGFubmVs');

    $this->apple = fn () => Http::response('', 503);
    $job = new DeleteLiveActivityChannelJob($this->thread->id, 'dGVzdC1jaGFubmVs');
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(2);
    $queueJob->shouldReceive('release')->once()->with(30);
    $job->setJob($queueJob);

    $job->handle(app(ApnsClient::class), app(ApnsConfig::class));
});

it('tries a refused delete again a day later when the thread let go of the channel', function (?string $column, bool $isRepeated) {
    Exceptions::fake();
    Queue::fake();
    $this->thread->forceFill(['live_activity_channel' => $column])->save();
    $this->apple = fn () => Http::response(['reason' => 'InternalServerError'], 400);

    app()->call([new DeleteLiveActivityChannelJob($this->thread->id, 'old-channel'), 'handle']);

    Queue::assertPushed(DeleteLiveActivityChannelJob::class, $isRepeated ? 1 : 0);
    if ($isRepeated) {
        Queue::assertPushed(DeleteLiveActivityChannelJob::class, fn ($job): bool => $job->channelId === 'old-channel' && now()->diffInHours($job->delay) > 23);
    }
})->with(['no channel' => [null, true], 'a newer channel' => ['newer-channel', true], 'still this channel' => ['old-channel', false]]);
