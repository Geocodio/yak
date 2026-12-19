<?php

use App\Enums\SteeringMode;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** @return array{0: Thread, 1: User} */
function runningThreadForDelivery(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $user = User::factory()->create();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    return [$thread, $user];
}

it('queues a message for after the turn when the composer asks for it', function () {
    [$thread, $user] = runningThreadForDelivery();

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'Then update the docs', 'delivery' => 'after_turn'])
        ->assertOk()->assertJsonPath('status', 'queued');

    expect(PendingSteeringMessage::where('text', 'Then update the docs')->sole()->mode)->toBe(SteeringMode::Queue);
});

it('steers the running turn by default', function () {
    [$thread, $user] = runningThreadForDelivery();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'Use the staging bucket'])
        ->assertOk()->assertJsonPath('status', 'sent');
});

it('rejects an unknown delivery', function () {
    [$thread, $user] = runningThreadForDelivery();

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'Hi', 'delivery' => 'later'])
        ->assertUnprocessable()->assertJsonValidationErrors('delivery');
});
