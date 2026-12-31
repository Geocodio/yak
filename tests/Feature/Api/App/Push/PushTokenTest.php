<?php

use App\Enums\PushTokenKind;
use App\Models\DevicePushToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractFixture;

function pushTokenPath(string $kind = 'alert'): string
{
    return "/api/app/v1/push-tokens/{$kind}";
}

beforeEach(function () {
    fakeApns();
    [$this->device, $this->headers] = phoneWithHeaders();
    $this->body = ['token' => str_repeat('ab', 32), 'environment' => 'production'];
});

it('stores one token of each kind in lowercase, keeps them apart and removes them one by one', function () {
    foreach (['alert', 'live_activity_start', 'widget'] as $kind) {
        $this->putJson(pushTokenPath($kind), ['token' => str_repeat('AB', 32), 'environment' => 'production'], $this->headers)->assertNoContent();
    }

    $rows = DevicePushToken::query()->where('device_id', $this->device->id)->get();
    expect($rows->map(fn (DevicePushToken $row): array => [$row->kind->value, $row->token, $row->environment])->all())
        ->toBe(array_map(fn (string $kind): array => [$kind, str_repeat('ab', 32), 'production'], ['alert', 'live_activity_start', 'widget']));

    $alert = $rows->first();
    $this->travel(5)->minutes();
    $this->putJson(pushTokenPath(), $this->body, $this->headers)->assertNoContent();
    expect($alert->fresh()->updated_at->equalTo($alert->updated_at))->toBeTrue();

    $alert->update(['last_error' => '400 BadDeviceToken']);
    $this->putJson(pushTokenPath(), ['token' => str_repeat('cd', 32), 'environment' => 'production'], $this->headers)->assertNoContent();
    expect([$alert->fresh()->token, $alert->fresh()->last_error])->toBe([str_repeat('cd', 32), null]);

    $this->deleteJson(pushTokenPath('widget'), [], $this->headers)->assertNoContent();
    $this->deleteJson(pushTokenPath('widget'), [], $this->headers)->assertNoContent();
    expect(DevicePushToken::query()->orderBy('id')->get()->map->kind->all())->toBe([PushTokenKind::Alert, PushTokenKind::LiveActivityStart]);
});

it('moves a token that another device registered and leaves the rest of that person alone', function () {
    $other = User::factory()->create(['name' => 'Other person', 'email' => 'other@example.test']);
    $moved = alertTokenFor($other, str_repeat('ab', 32));
    $kept = DevicePushToken::factory()->create(['device_id' => $moved->device_id, 'kind' => PushTokenKind::LiveActivityStart, 'token' => str_repeat('ab', 32)]);
    $untouched = alertTokenFor($other, str_repeat('cd', 32));
    $widget = DevicePushToken::factory()->create(['device_id' => $untouched->device_id, 'kind' => PushTokenKind::Widget, 'token' => str_repeat('34', 32)]);
    $before = [$kept->fresh()->toArray(), $untouched->fresh()->toArray(), $widget->fresh()->toArray(), $other->fresh()->push_event_preferences];

    $this->putJson(pushTokenPath(), $this->body, $this->headers)->assertNoContent();
    expect($moved->fresh())->toBeNull()
        ->and(DevicePushToken::query()->where('device_id', $this->device->id)->count())->toBe(1);

    $this->putJson(pushTokenPath('widget'), ['token' => str_repeat('ef', 32), 'environment' => 'production'], $this->headers)->assertNoContent();
    $this->putJson('/api/app/v1/notifications', ['events' => ['needs_you' => false]], $this->headers)->assertOk();
    $this->deleteJson(pushTokenPath(), [], $this->headers)->assertNoContent();
    $this->deleteJson(pushTokenPath('widget'), [], $this->headers)->assertNoContent();

    expect([$kept->fresh()->toArray(), $untouched->fresh()->toArray(), $widget->fresh()->toArray(), $other->fresh()->push_event_preferences])->toBe($before)
        ->and(DevicePushToken::query()->orderBy('id')->pluck('id')->all())->toBe([$kept->id, $untouched->id, $widget->id]);
});

it('takes only builds of its own environment, and any build without a key', function () {
    $sandbox = ['token' => str_repeat('ab', 32), 'environment' => 'sandbox'];
    $response = $this->putJson(pushTokenPath(), $sandbox, $this->headers)
        ->assertStatus(409)
        ->assertJsonPath('error', 'push_environment_mismatch')
        ->assertJsonPath('message', 'This Yak sends notifications to production builds only. Install the build from TestFlight to get notifications.')
        ->assertJsonPath('details', ['expected' => 'production', 'given' => 'sandbox']);
    ContractFixture::assertMatches('app', 'error-push-environment-mismatch', $response->json());
    $this->putJson(pushTokenPath('widget'), $sandbox, $this->headers)->assertStatus(409)->assertJsonPath('error', 'push_environment_mismatch');
    expect(DevicePushToken::query()->count())->toBe(0);

    config(['yak.apns.key_path' => '']);
    $this->putJson(pushTokenPath(), $sandbox, $this->headers)->assertNoContent();
    expect(DevicePushToken::query()->sole()->environment)->toBe('sandbox');
});

it('refuses a bad body and an unknown kind', function () {
    $this->putJson(pushTokenPath(), ['token' => 'zz'], $this->headers)
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed')
        ->assertJsonStructure(['details' => ['errors' => ['token', 'environment']]]);

    foreach (['live_activity', 'unknown'] as $kind) {
        $this->putJson(pushTokenPath($kind), $this->body, $this->headers)->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->deleteJson(pushTokenPath($kind), [], $this->headers)->assertNotFound()->assertJsonPath('error', 'not_found');
    }

    expect(DevicePushToken::query()->count())->toBe(0);
});

it('locks the device row before it writes the token, so a concurrent repeat cannot hit the unique key', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = str_replace('`', '"', $query->sql);
    });

    $this->putJson(pushTokenPath(), $this->body, $this->headers)->assertNoContent();

    $lockIndex = collect($queries)->search(fn ($sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from "devices" where "devices"."id" = ') && ! str_contains($sql, 'token_hash'));
    $insertIndex = collect($queries)->search(fn ($sql) => str_starts_with($sql, 'insert into "device_push_tokens"'));
    expect($lockIndex)->not->toBeFalse()->and($insertIndex)->not->toBeFalse()->and($lockIndex)->toBeLessThan($insertIndex);
});

it('answers 503 when the database lock wait runs out', function () {
    DevicePushToken::creating(fn () => throw lockWaitTimeout());

    $this->putJson(pushTokenPath(), $this->body, $this->headers)
        ->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is busy with another request for this device. Try again in a few seconds.');
});
