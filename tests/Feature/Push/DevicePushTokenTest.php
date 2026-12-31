<?php

use App\Enums\PushTokenKind;
use App\Models\Device;
use App\Models\DeviceLiveActivity;
use App\Models\DevicePushToken;
use App\Models\Thread;
use App\Models\User;
use App\Services\Devices\DeviceRevoker;
use Illuminate\Database\UniqueConstraintViolationException;

it('keeps one token per device and kind and one activity per device and thread', function () {
    $token = alertTokenFor(User::factory()->create());
    $row = DeviceLiveActivity::factory()->create(['device_id' => $token->device_id]);

    expect(fn () => DevicePushToken::factory()->create(['device_id' => $token->device_id, 'kind' => PushTokenKind::Alert]))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DeviceLiveActivity::factory()->create(['device_id' => $row->device_id, 'thread_id' => $row->thread_id]))
        ->toThrow(UniqueConstraintViolationException::class);

    DevicePushToken::factory()->create(['device_id' => $token->device_id, 'kind' => PushTokenKind::LiveActivityStart]);
    DeviceLiveActivity::factory()->create(['device_id' => $row->device_id, 'thread_id' => Thread::factory()]);

    expect(DevicePushToken::query()->where('device_id', $token->device_id)->count())->toBe(2)
        ->and(DeviceLiveActivity::query()->where('device_id', $row->device_id)->count())->toBe(2);
});

it('removes the tokens and activities of a revoked device only, and keeps the device', function () {
    $user = User::factory()->create();
    $token = alertTokenFor($user);
    $other = alertTokenFor($user, str_repeat('b2', 32));
    DevicePushToken::factory()->create(['device_id' => $token->device_id, 'kind' => PushTokenKind::LiveActivityStart]);
    DeviceLiveActivity::factory()->create(['device_id' => $token->device_id]);
    DeviceLiveActivity::factory()->create(['device_id' => $other->device_id]);

    app(DeviceRevoker::class)->revoke($token->device);

    expect(Device::query()->whereKey($token->device_id)->exists())->toBeTrue()
        ->and(DevicePushToken::query()->pluck('device_id')->all())->toBe([$other->device_id])
        ->and(DeviceLiveActivity::query()->pluck('device_id')->all())->toBe([$other->device_id]);
});

it('delivers only to tokens of phones that are not revoked', function () {
    $user = User::factory()->create();
    $phone = alertTokenFor($user);
    alertTokenFor($user, str_repeat('c3', 32))->device->forceFill(['revoked_at' => now()])->save();
    DevicePushToken::factory()->create(['device_id' => Device::factory()->forUser($user)->create()->id]);

    expect(DevicePushToken::query()->deliverable()->pluck('id')->all())->toBe([$phone->id]);
});

it('takes the push tables down and up again', function () {
    $migrations = array_map(fn (string $name) => require database_path("migrations/{$name}.php"), [
        '2026_12_10_010001_create_device_push_tokens_table',
        '2026_12_10_010002_create_device_live_activities_table',
        '2026_12_10_010003_add_live_activity_channel_to_threads_table',
    ]);
    $exist = fn (): array => [Schema::hasTable('device_push_tokens'), Schema::hasTable('device_live_activities'), Schema::hasColumn('threads', 'live_activity_channel')];

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }
    expect($exist())->toBe([false, false, false]);

    foreach ($migrations as $migration) {
        $migration->up();
    }
    expect($exist())->toBe([true, true, true]);
});
