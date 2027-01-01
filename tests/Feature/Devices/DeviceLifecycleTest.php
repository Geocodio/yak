<?php

use App\Enums\ThreadOwnerSide;
use App\Events\DeviceRevoked;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Device;
use App\Models\DeviceAuthorization;
use App\Models\Thread;
use App\Models\User;
use App\Services\Devices\DeviceRevoker;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

it('hands the threads of a revoked device back to Yak once', function (): void {
    Event::fake([DeviceRevoked::class]);
    $device = Device::factory()->create();
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['title' => 'Keep me']);
    $idle = Device::factory()->create();
    // Creating the thread already queued a pass, which holds the unique lock.
    Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id)->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);

    app(DeviceRevoker::class)->revoke($device);
    app(DeviceRevoker::class)->revoke($device);
    app(DeviceRevoker::class)->revoke($idle);

    $thread->refresh();
    expect($thread->owner_side)->toBe(ThreadOwnerSide::Yak)
        ->and($thread->owner_device_id)->toBeNull()
        ->and($thread->title)->toBe('Keep me')
        ->and($idle->fresh()->isRevoked())->toBeTrue();
    Event::assertDispatchedTimes(DeviceRevoked::class, 2);
    Event::assertDispatched(DeviceRevoked::class, fn (DeviceRevoked $event): bool => $event->device->is($device) && $event->handedBackThreadIds === [$thread->id]);
    Event::assertDispatched(DeviceRevoked::class, fn (DeviceRevoked $event): bool => $event->device->is($idle) && $event->handedBackThreadIds === []);
    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
});

it('lets a client remove its own device, after which its token is device_revoked', function (string $api, Closure $signIn): void {
    [$device, $headers] = $signIn();

    $this->deleteJson("/api/{$api}/v1/device", [], $headers)->assertNoContent();

    expect($device->fresh()->isRevoked())->toBeTrue();
    $this->deleteJson("/api/{$api}/v1/device", [], $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');
})->with([
    'computer' => ['cli', fn () => signedInDevice()],
    'phone' => ['app', fn () => signedInDevice('phone')],
]);

it('revokes phones and Macs idle for more than 90 days and never a computer', function (): void {
    $user = User::factory()->create();
    $create = fn (string $kind, array $attributes) => ($kind === 'computer' ? Device::factory() : Device::factory()->{$kind}())->forUser($user)->create($attributes);
    $idle = [
        $create('phone', ['last_seen_at' => now()->subDays(91)]),
        $create('mac', ['last_seen_at' => now()->subDays(91)]),
        $create('phone', ['last_seen_at' => null, 'created_at' => now()->subDays(91)]),
    ];
    $kept = [
        $create('phone', ['last_seen_at' => now()->subDays(89)]),
        $create('phone', ['last_seen_at' => null, 'created_at' => now()->subDays(5)]),
        $create('computer', ['last_seen_at' => now()->subDays(400)]),
    ];

    // Three idle devices in batches of two: every batch is handled.
    $this->artisan('yak:revoke-idle-phones', ['--chunk' => 2])->expectsOutput('Revoked 3 idle phones and Macs.')->assertSuccessful();

    foreach ($idle as $device) {
        expect($device->fresh()->isRevoked())->toBeTrue();
    }

    foreach ($kept as $device) {
        expect($device->fresh()->isRevoked())->toBeFalse();
    }

    $revokedAt = $idle[0]->fresh()->revoked_at;
    $this->travel(1)->minutes();
    $this->artisan('yak:revoke-idle-phones')->expectsOutput('Revoked 0 idle phones and Macs.')->assertSuccessful();
    expect($idle[0]->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue();
});

it('counts as live only Macs that are not revoked and were used within a week', function (): void {
    $user = User::factory()->create();
    $mac = fn (array $attributes) => Device::factory()->mac()->forUser($user)->create($attributes);
    $mac(['last_seen_at' => now()->subDays(8)]);
    $mac(['last_seen_at' => null, 'created_at' => now()->subDays(30)]);
    $mac(['last_seen_at' => now(), 'revoked_at' => now()]);
    Device::factory()->forUser($user)->create(['last_seen_at' => now()]);
    expect($user->hasMacDevice())->toBeFalse();

    $live = $mac(['last_seen_at' => now()->subDays(6)]);
    $new = $mac(['last_seen_at' => null, 'created_at' => now()->subDay()]);

    expect(Device::query()->liveMacs()->orderBy('id')->pluck('id')->all())->toBe([$live->id, $new->id])
        ->and($user->hasMacDevice())->toBeTrue();
});

it('frees owned threads when a device is deleted and prunes sign-ins that expired a day ago', function (): void {
    $device = Device::factory()->create();
    $thread = Thread::factory()->create(['owner_device_id' => $device->id]);
    expect($device->ownedThreads()->count())->toBe(1);

    $device->delete();
    expect($thread->fresh()->owner_device_id)->toBeNull();

    DeviceAuthorization::factory()->create(['expires_at' => now()->subHours(23)]);
    $old = DeviceAuthorization::factory()->create(['expires_at' => now()->subDays(2)]);
    expect((new DeviceAuthorization)->prunable()->pluck('id')->all())->toBe([$old->id]);
});
