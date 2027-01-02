<?php

use App\Enums\LiveActivityState;
use App\Enums\PushTokenKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Events\TurnStarted;
use App\Jobs\Push\BroadcastLiveActivityJob;
use App\Jobs\Push\StartLiveActivityJob;
use App\Models\Device;
use App\Models\DeviceLiveActivity;
use App\Models\DevicePushToken;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\LiveActivities\LiveActivities;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00', 'UTC'));
    $this->driver = User::factory()->create(['name' => 'Test person']);
    $this->thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'public_id' => 'd0e515ef', 'owner_user_id' => $this->driver->id]);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'driver_user_id' => $this->driver->id, 'turn_state' => TurnState::Running, 'started_at' => now()]);
    $this->phone = startTokenFor($this->driver);
});

function startTokenFor(User $user, string $token = 'b2'): DevicePushToken
{
    $device = Device::factory()->phone()->forUser($user)->create(['name' => 'Test phone']);

    return DevicePushToken::factory()->create(['device_id' => $device->id, 'kind' => PushTokenKind::LiveActivityStart, 'token' => str_repeat($token, 32)]);
}

/**
 * @return list<array<string, mixed>>
 */
function startPushBodies(): array
{
    return array_map(fn ($request) => json_decode($request->body(), true), apnsRequests('/3/device/'));
}

function activityHoursAgo(int $deviceId, Thread $thread, int $hours, string $source = 'app'): DeviceLiveActivity
{
    return DeviceLiveActivity::factory()->create(['device_id' => $deviceId, 'thread_id' => $thread->id, 'source' => $source, 'started_at' => now()->subHours($hours)]);
}

it('starts one activity on a phone when a turn starts on the web', function () {
    fakeApns();

    event(new TurnStarted($this->run));
    event(new TurnStarted($this->run));

    $requests = apnsRequests('/3/device/');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->header('apns-push-type'))->toBe(['liveactivity'])
        ->and($requests[0]->header('apns-topic'))->toBe(['com.example.yak.push-type.liveactivity'])
        ->and(apnsRequests('/1/apps/'))->toHaveCount(1)
        ->and(DeviceLiveActivity::query()->sole()->source)->toBe('server')
        ->and($this->thread->fresh()->live_activity_channel)->toBe('dGVzdC1jaGFubmVs');
    ContractFixture::assertMatches('app', 'push/live-activity-start', startPushBodies()[0]);
});

it('starts a private thread with its title until it read a sensitive connection', function () {
    fakeApns();
    $this->thread->update(['visibility' => 'private']);

    event(new TurnStarted($this->run));

    $body = startPushBodies()[0];
    expect($body['aps']['attributes']['title'])->toBe('Retry failed uploads')
        ->and($body['aps']['alert']['title'])->toBe('Retry failed uploads')
        ->and($body['aps']['content-state']['isPrivate'])->toBeFalse();

    readsSensitiveConnection($this->thread);
    DeviceLiveActivity::query()->delete();
    event(new TurnStarted($this->run));

    $body = startPushBodies()[1];
    expect($body['aps']['attributes']['title'])->toBe('Private thread')
        ->and($body['aps']['alert']['title'])->toBe('Private thread')
        ->and($body['aps']['content-state'])->toMatchArray(['step' => '', 'isPrivate' => true])
        ->and(json_encode($body))->not->toContain('Retry failed uploads');
    ContractFixture::assertMatches('app', 'push/live-activity-start-private', $body);
});

it('never starts a fourth activity within 8 hours', function () {
    fakeApns();
    foreach ([1, 2, 3] as $hours) {
        activityHoursAgo($this->phone->device_id, Thread::factory()->create(), $hours);
    }

    event(new TurnStarted($this->run));
    expect(apnsRequests('/3/device/'))->toBeEmpty()->and(DeviceLiveActivity::query()->count())->toBe(3);

    DeviceLiveActivity::query()->where('started_at', '<', now()->subHours(2))->update(['started_at' => now()->subHours(9)]);
    event(new TurnStarted($this->run));
    expect(apnsRequests('/3/device/'))->toHaveCount(1);
});

it('replaces a leftover row of the same thread', function () {
    fakeApns();
    activityHoursAgo($this->phone->device_id, $this->thread, 9);

    event(new TurnStarted($this->run));

    $row = DeviceLiveActivity::query()->sole();
    expect(apnsRequests('/3/device/'))->toHaveCount(1)
        ->and($row->source)->toBe('server')
        ->and($row->started_at->equalTo(now()))->toBeTrue();
});

it('updates rather than starts an activity the phone reported', function () {
    fakeApns();
    $this->thread->update(['live_activity_channel' => 'dGVzdC1jaGFubmVs']);
    activityHoursAgo($this->phone->device_id, $this->thread, 0);

    event(new TurnStarted($this->run));

    expect(apnsRequests('/3/device/'))->toBeEmpty()->and(apnsRequests('/4/broadcasts/'))->toHaveCount(1);
    $body = json_decode(apnsRequests('/4/broadcasts/')[0]->body(), true);
    expect($body['aps']['event'])->toBe('update')
        ->and($body['aps']['content-state'])->toMatchArray(['state' => 'working', 'step' => 'Starting']);
});

it('starts nothing where no activity belongs', function (Closure $arrange) {
    fakeApns();
    $arrange($this->thread, $this->run);

    event(new TurnStarted($this->run->fresh()));

    expect(apnsRequests('/3/device/'))->toBeEmpty()->and(DeviceLiveActivity::query()->count())->toBe(0);
})->with([
    'a sub-thread' => [fn (Thread $thread) => $thread->update(['parent_thread_id' => Thread::factory()->create()->id])],
    'a thread on a computer' => [fn (Thread $thread) => $thread->update(['owner_side' => ThreadOwnerSide::Device])],
    'a closed thread' => [fn (Thread $thread) => $thread->update(['status' => 'closed', 'closed_at' => now()])],
    'a run without a driver' => [fn (Thread $thread, TaskRun $run) => $run->update(['driver_user_id' => null])],
    'a driver who cannot see the thread' => [fn (Thread $thread) => $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])],
]);

it('starts on each of the driver\'s phones, not on a revoked one and not on another person\'s', function () {
    fakeApns();
    Queue::fake();
    $second = startTokenFor($this->driver, 'c3');
    startTokenFor($this->driver, 'e5')->device->forceFill(['revoked_at' => now()])->save();
    startTokenFor(User::factory()->create(), 'd4');

    event(new TurnStarted($this->run));

    expect(Queue::pushed(StartLiveActivityJob::class)->map(fn ($job) => $job->pushTokenId)->all())
        ->toEqualCanonicalizing([$this->phone->id, $second->id])
        ->and(DeviceLiveActivity::query()->count())->toBe(2);
});

it('sends nothing from a start job that came too late', function (Closure $arrange) {
    fakeApns();
    $row = activityHoursAgo($this->phone->device_id, $this->thread, 0, 'server');
    $job = new StartLiveActivityJob($row->id, $this->phone->id, $this->run->id);
    $arrange($this->thread, $this->phone);

    app()->call([$job, 'handle']);

    expect(Http::recorded())->toBeEmpty()->and(DeviceLiveActivity::query()->count())->toBe(0);
})->with([
    'after an end removed its row' => [fn (Thread $thread) => app(LiveActivities::class)->end($thread, LiveActivityState::Finished)],
    'after the phone was revoked' => [fn (Thread $thread, DevicePushToken $phone) => $phone->device->forceFill(['revoked_at' => now()])->save()],
]);

it('drops a start token Apple no longer knows', function () {
    fakeApns(['api.push.apple.com/*' => Http::response(['reason' => 'Unregistered'], 410)]);

    event(new TurnStarted($this->run));

    expect(DevicePushToken::query()->whereKey($this->phone->id)->exists())->toBeFalse()
        ->and(DeviceLiveActivity::query()->count())->toBe(0);
});

it('removes the row when Apple refuses the channel for good or the job fails for good', function () {
    Exceptions::fake();
    fakeApns(['api-manage-broadcast.push.apple.com:2196/*' => Http::response(['reason' => 'BroadcastFeatureNotEnabled'], 400)]);
    $row = activityHoursAgo($this->phone->device_id, $this->thread, 0, 'server');

    app()->call([new StartLiveActivityJob($row->id, $this->phone->id, $this->run->id), 'handle']);

    expect(DeviceLiveActivity::query()->count())->toBe(0)
        ->and(apnsRequests('/3/device/'))->toBeEmpty()
        ->and(apnsRequests('/channels'))->toHaveCount(1);

    $row = activityHoursAgo($this->phone->device_id, $this->thread, 0, 'server');
    (new StartLiveActivityJob($row->id, $this->phone->id, $this->run->id))->failed(new RuntimeException('boom'));
    expect(DeviceLiveActivity::query()->count())->toBe(0);
});

it('queues nothing for a turn without a key', function () {
    fakeApns();
    config(['yak.apns.key_path' => null]);
    Queue::fake();

    event(new TurnStarted($this->run));
    event(new TurnFailed($this->run));

    Queue::assertNotPushed(StartLiveActivityJob::class);
    Queue::assertNotPushed(BroadcastLiveActivityJob::class);
    expect(DeviceLiveActivity::query()->count())->toBe(0);
});

it('starts on a new channel when the people who can see the thread changed', function () {
    fakeApns();
    $this->thread->update(['live_activity_channel' => 'old-channel', 'visibility' => 'private']);
    activityHoursAgo(startTokenFor(User::factory()->create(), 'c3')->device_id, $this->thread, 1);

    event(new TurnStarted($this->run));

    $broadcasts = apnsRequests('/4/broadcasts/');
    expect($broadcasts)->toHaveCount(1)
        ->and(json_decode($broadcasts[0]->body(), true)['aps']['event'])->toBe('end')
        ->and($broadcasts[0]->header('apns-channel-id'))->toBe(['old-channel'])
        ->and(startPushBodies())->toHaveCount(1)
        ->and(startPushBodies()[0]['aps']['input-push-channel'])->toBe('dGVzdC1jaGFubmVs')
        ->and(DeviceLiveActivity::query()->sole()->device_id)->toBe($this->phone->device_id);
});
