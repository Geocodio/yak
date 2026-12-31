<?php

use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ContractFixture;

const NOTIFICATIONS_PATH = '/api/app/v1/notifications';

it('reads every switch, a missing one as on, and changes only the ones sent', function () {
    [$device, $headers] = phoneWithHeaders();
    $device->user->forceFill(['push_event_preferences' => ['stack_usage' => false]])->save();

    $response = $this->getJson(NOTIFICATIONS_PATH, $headers)->assertOk();

    ContractFixture::assertMatches('app', 'notifications', $response->json());
    expect(array_keys($response->json('events')))->toBe(['needs_you', 'turn_finished', 'stack_usage', 'pull_request', 'request_started', 'mention', 'decision', 'review_for_you', 'ready_to_merge', 'merged', 'collecting_dust'])
        ->and($response->json('events.mention'))->toBeTrue()
        ->and($response->json('events.decision'))->toBeTrue()
        ->and($response->json('events.stack_usage'))->toBeFalse()
        ->and($response->json('events.needs_you'))->toBeTrue();

    [$fresh, $freshHeaders] = phoneWithHeaders(['user_id' => User::factory()->create()->id]);
    $response = $this->putJson(NOTIFICATIONS_PATH, ['events' => ['turn_finished' => false]], $freshHeaders)->assertOk();

    ContractFixture::assertMatches('app', 'notifications-updated', $response->json());
    expect($response->json('events.turn_finished'))->toBeFalse()
        ->and($response->json('events.needs_you'))->toBeTrue()
        ->and($fresh->user->fresh()->push_event_preferences)->toBe(['turn_finished' => false]);
});

it('keeps both of two quick toggles, and nothing when the lock wait runs out', function () {
    [$device, $headers] = phoneWithHeaders();
    $stale = $device->user->fresh();

    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['needs_you' => false]], $headers)->assertOk();
    $stale->setPushPreferences(['pull_request' => false]);
    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['stack_usage' => false]], $headers)->assertOk();

    $all = ['needs_you' => false, 'pull_request' => false, 'stack_usage' => false];
    expect($device->user->fresh()->push_event_preferences)->toBe($all)
        ->and($stale->push_event_preferences)->toBe(['needs_you' => false, 'pull_request' => false])
        ->and($stale->isDirty())->toBeFalse();

    User::saving(fn () => throw lockWaitTimeout());

    expect(fn () => $stale->setPushPreferences(['mention' => false]))->toThrow(HttpException::class)
        ->and($stale->isDirty())->toBeFalse()
        ->and($stale->push_event_preferences)->not->toHaveKey('mention');

    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['mention' => false]], $headers)
        ->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still saving another change to your notifications. Try again in a moment.');
});

it('ignores unknown keys, and refuses a body with none known or a bad value', function () {
    [$device, $headers] = phoneWithHeaders();

    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['nonsense' => true]], $headers)
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed')
        ->assertJsonPath('details.errors.events.0', 'Choose at least one notification to change.');

    foreach ([['events' => []], [], ['events' => 'all']] as $body) {
        $this->putJson(NOTIFICATIONS_PATH, $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['events']]]);
    }

    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['needs_you' => 'maybe']], $headers)
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['events.needs_you']]]);
    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['needs_you' => false, 'nonsense' => true]], $headers)->assertOk();
    expect($device->user->fresh()->push_event_preferences)->toBe(['needs_you' => false]);
});

it('shares the switches with the web', function () {
    [$device, $headers] = phoneWithHeaders();
    $this->putJson(NOTIFICATIONS_PATH, ['events' => ['pull_request' => false]], $headers)->assertOk();

    $this->actingAs($device->user->fresh())->get('/settings/notifications')
        ->assertInertia(fn ($page) => $page->where('events.pull_request', false)->where('events.needs_you', true));

    $this->actingAs($device->user)->put('/settings/notifications', ['needs_you' => false, 'turn_finished' => true, 'stack_usage' => true, 'pull_request' => true, 'request_started' => true, 'mention' => false, 'decision' => true, 'review_for_you' => true, 'ready_to_merge' => true, 'merged' => true, 'collecting_dust' => true])->assertRedirect();
    $this->getJson(NOTIFICATIONS_PATH, $headers)->assertJsonPath('events.needs_you', false)->assertJsonPath('events.pull_request', true)->assertJsonPath('events.mention', false);
});
