<?php

use App\Enums\TeleportState;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Teleport\TeleportPageState;
use Illuminate\Support\Facades\Gate;

it('marks the thread waiting without touching the running turn', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $this->actingAs($user)->post(route('threads.teleport-request.store', $thread), ['running_turn' => 'stop'])->assertRedirect();

    $thread->refresh();
    expect($thread->waiting_for_computer_at)->not->toBeNull()
        ->and($thread->teleport_requested_running_turn)->toBe('stop')
        ->and($thread->owner_side->value)->toBe('yak');
});

it('rejects a request on a thread that is moving or on a computer', function (Closure $make) {
    $thread = $make();

    $this->actingAs(User::factory()->create())->postJson(route('threads.teleport-request.store', $thread))->assertStatus(409);

    expect($thread->refresh()->waiting_for_computer_at)->toBeNull();
})->with([
    'device-owned' => [fn () => Thread::factory()->ownedByDevice()->create()],
    'open teleport' => [function () {
        $thread = Thread::factory()->create();
        Teleport::factory()->down()->create(['thread_id' => $thread->id]);

        return $thread;
    }],
]);

it('rejects an invalid running turn choice', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('threads.teleport-request.store', Thread::factory()->create()), ['running_turn' => 'nope'])
        ->assertSessionHasErrors('running_turn');
});

it('clears the mark and cancels an open teleport on destroy', function () {
    $thread = Thread::factory()->create(['waiting_for_computer_at' => now(), 'teleport_requested_running_turn' => 'wait']);
    $teleport = Teleport::factory()->down()->create(['thread_id' => $thread->id]);

    $this->actingAs(User::factory()->create())->delete(route('threads.teleport-request.destroy', $thread))->assertRedirect();

    $thread->refresh();
    expect($thread->waiting_for_computer_at)->toBeNull()
        ->and($thread->teleport_requested_running_turn)->toBeNull()
        ->and($thread->owner_side->value)->toBe('yak')
        ->and($teleport->refresh()->state)->toBe(TeleportState::Cancelled)
        ->and($teleport->failure_code)->toBe('user_cancelled');
});

it('answers 404 on both routes for a private thread of someone else', function () {
    $thread = Thread::factory()->private()->create();

    $this->actingAs(User::factory()->create());

    // Invalid input too: the answer must not depend on what was sent.
    $this->postJson(route('threads.teleport-request.store', $thread), ['running_turn' => 'nope'])->assertNotFound();
    $this->deleteJson(route('threads.teleport-request.destroy', $thread))->assertNotFound();
    $this->postJson(route('threads.teleport-request.store', 999999))->assertNotFound();
});

it('answers 404 on both routes when the policy hides the thread', function () {
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);
    $thread = Thread::factory()->create(['waiting_for_computer_at' => now()]);

    $this->actingAs(User::factory()->create());

    $this->postJson(route('threads.teleport-request.store', $thread), ['running_turn' => 'nope'])->assertNotFound();
    $this->deleteJson(route('threads.teleport-request.destroy', $thread))->assertNotFound();

    expect($thread->refresh()->waiting_for_computer_at)->not->toBeNull();
});

it('refuses both routes to a person who may not drive the thread', function () {
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
    $thread = Thread::factory()->create(['waiting_for_computer_at' => now()]);

    $this->actingAs(User::factory()->create());

    $this->postJson(route('threads.teleport-request.store', $thread), ['running_turn' => 'nope'])->assertForbidden();
    $this->deleteJson(route('threads.teleport-request.destroy', $thread))->assertForbidden();

    expect($thread->refresh()->waiting_for_computer_at)->not->toBeNull();
});

it('rejects guests', function () {
    $this->post(route('threads.teleport-request.store', Thread::factory()->create()))->assertRedirectToRoute('login');
});

it('marks a private thread waiting only with the acknowledgement', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();

    $this->actingAs($owner)
        ->post(route('threads.teleport-request.store', $thread))
        ->assertSessionHasErrors('acknowledged_private_publish');

    expect($thread->refresh()->waiting_for_computer_at)->toBeNull();

    $this->post(route('threads.teleport-request.store', $thread), ['acknowledged_private_publish' => true])->assertRedirect();

    expect($thread->refresh()->waiting_for_computer_at)->not->toBeNull();
});

it('only the owner asks to move a private thread that is not published yet', function () {
    $guest = User::factory()->create(['name' => 'Sam Lee']);
    $thread = Thread::factory()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    $this->actingAs($guest)->postJson(route('threads.teleport-request.store', $thread), ['acknowledged_private_publish' => true])->assertStatus(409);

    expect($thread->refresh()->waiting_for_computer_at)->toBeNull()
        ->and(app(TeleportPageState::class)->for($thread, $guest)['canTeleport'])->toBeFalse()
        ->and(app(TeleportPageState::class)->for($thread, User::query()->findOrFail($thread->effectiveOwnerUserId()))['canTeleport'])->toBeTrue();
});
