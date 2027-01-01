<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContractFixture;

require_once __DIR__ . '/../../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../../Support/ThreadTurnsHelpers.php';

/** @return array{0: Thread, 1: User, 2: PendingSteeringMessage} */
function appQueuedThread(string $text = 'Then update the docs'): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $user = User::factory()->create(['name' => 'Test person']);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();
    $message = app(ThreadTurns::class)->steer($thread, $text, $user, null, source: 'thread', isQueueOnly: true);

    return [$thread, $user, $message];
}

function appQueuedPath(Thread $thread, string $uuid): string
{
    return appThreadPath($thread, "/queued-messages/{$uuid}");
}

it('edits the text of a queued message and keeps it queued when no turn can take the switch to steer', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user, $message] = appQueuedThread();
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();
    $headers = phoneHeadersFor($user);

    $response = $this->patchJson(appQueuedPath($thread, $message->uuid), ['mode' => 'steer', 'text' => 'Then update the README'], $headers)
        ->assertOk()->assertJson(['status' => 'updated']);

    expect($message->fresh())->text->toBe('Then update the README')->mode->toBe(SteeringMode::Queue)
        ->and(ThreadTurnMessage::where('uuid', $message->uuid)->exists())->toBeFalse();
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();
    $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonFragment(['uuid' => $message->uuid, 'text' => 'Then update the README', 'mode' => 'queue', 'state' => 'pending']);
    ContractFixture::assertMatches('app', 'queued-message-updated', $response->json());
});

it('hands a message switched to steer to the running turn, also for a person who did not write it', function () {
    [$thread, , $message] = appQueuedThread();
    $this->mock(ThreadCommands::class)->shouldReceive('steer')->once();

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['mode' => 'steer'], phoneHeadersFor(User::factory()->create()))->assertOk()->assertJson(['status' => 'updated']);

    expect($message->fresh()->mode)->toBe(SteeringMode::Steer)
        ->and(ThreadTurnMessage::where('uuid', $message->uuid)->exists())->toBeTrue();
});

it('keeps a message pending while a teleport is open', function () {
    [$thread, $user, $message] = appQueuedThread();
    Teleport::factory()->create(['thread_id' => $thread->id, 'user_id' => $user->id]);
    $this->mock(ThreadCommands::class)->shouldNotReceive('steer');

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['mode' => 'steer'], phoneHeadersFor($user))->assertOk();

    expect($message->fresh()->mode)->toBe(SteeringMode::Steer)
        ->and(ThreadTurnMessage::where('uuid', $message->uuid)->exists())->toBeFalse();
});

it('withdraws a queued message with its files', function () {
    Storage::fake('artifacts');
    [$thread, $user, $message] = appQueuedThread();
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $message->id]);
    Storage::disk('artifacts')->put($attachment->disk_path, 'png');
    $headers = phoneHeadersFor($user);

    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertNoContent();

    expect(PendingSteeringMessage::find($message->id))->toBeNull()
        ->and(TaskAttachment::find($attachment->id))->toBeNull();
    Storage::disk('artifacts')->assertMissing($attachment->disk_path);
    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertStatus(409)->assertJsonPath('error', 'message_delivered');
});

it('refuses to change a message that was already delivered', function () {
    [$thread, $user, $message] = appQueuedThread();
    $headers = phoneHeadersFor($user);
    $this->mock(ThreadCommands::class)->shouldReceive('steer')->once();
    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBeTrue();

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Something else'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'message_delivered')->assertJsonPath('message', 'Yak already has that message.');
    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertStatus(409)->assertJsonPath('error', 'message_delivered');

    expect($message->fresh()->text)->toBe('Then update the docs');
    $this->getJson(appThreadPath($thread), $headers)->assertOk()->assertJsonFragment(['uuid' => $message->uuid, 'text' => 'Then update the docs']);
});

it('refuses an edit that is not valid, and a uuid that is not one', function () {
    [$thread, $user, $message] = appQueuedThread();
    $headers = phoneHeadersFor($user);

    foreach ([[], ['mode' => 'later'], ['text' => ''], ['text' => str_repeat('a', 20001)]] as $body) {
        $this->patchJson(appQueuedPath($thread, $message->uuid), $body, $headers)->assertStatus(422);
    }

    $this->patchJson(appQueuedPath($thread, '123'), ['text' => 'x'], $headers)->assertNotFound();
    expect($message->fresh()->text)->toBe('Then update the docs');
});

it('finds no message of another thread, and none on a thread with no tasks', function () {
    [$thread, $user] = appQueuedThread();
    [, , $foreign] = appQueuedThread('Elsewhere');
    $empty = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);

    foreach ([appQueuedPath($thread, $foreign->uuid), appQueuedPath($empty, '7f2c1d9e-3b4a-4c5d-8e6f-0a1b2c3d4e5f')] as $path) {
        $this->patchJson($path, ['text' => 'Changed'], $headers)->assertStatus(409)->assertJsonPath('error', 'message_delivered');
        $this->deleteJson($path, [], $headers)->assertStatus(409)->assertJsonPath('error', 'message_delivered');
    }

    expect($foreign->fresh()->text)->toBe('Elsewhere');
});

it('refuses on a closed thread', function () {
    [$thread, $user, $message] = appQueuedThread();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $headers = phoneHeadersFor($user);

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Late'], $headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    expect(PendingSteeringMessage::find($message->id))->not->toBeNull();
});

it('lets only the author change the text and shows who can', function () {
    [$thread, $author, $message] = appQueuedThread();
    $other = User::factory()->create(['name' => 'Other person']);
    $authorHeaders = phoneHeadersFor($author);
    $otherHeaders = phoneHeadersFor($other);

    $this->getJson(appThreadPath($thread), $authorHeaders)->assertOk()->assertJsonFragment(['text' => 'Then update the docs', 'canEditText' => true]);
    $this->getJson(appThreadPath($thread), $otherHeaders)->assertOk()->assertJsonFragment(['text' => 'Then update the docs', 'canEditText' => false]);
    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Changed'], $otherHeaders)
        ->assertStatus(403)
        ->assertJsonPath('error', 'not_your_message')
        ->assertJsonPath('message', 'Only the person who wrote this message can change its text.');
    expect($message->fresh()->text)->toBe('Then update the docs');

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Then update the README'], $authorHeaders)->assertOk();
    expect($message->fresh()->text)->toBe('Then update the README');
});

it('keeps the text of a reviewer message and of one without an author, and never steers a review', function () {
    [$thread, $user, $message] = appQueuedThread();
    $headers = phoneHeadersFor($user);
    $message->forceFill(['reviewer_login' => 'alice'])->save();

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Edited'], $headers)->assertStatus(403)->assertJsonPath('error', 'not_your_message');
    $this->patchJson(appQueuedPath($thread, $message->uuid), ['mode' => 'steer'], $headers)
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed')
        ->assertJsonPath('details.errors.mode.0', 'A GitHub review waits for the follow-up, so the reviewer is asked to look again.');

    $message->forceFill(['reviewer_login' => null, 'author_user_id' => null])->save();
    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'Edited'], $headers)->assertStatus(403)->assertJsonPath('error', 'not_your_message');

    expect($message->fresh())->text->toBe('Then update the docs')->mode->toBe(SteeringMode::Queue);
});

it('lets only the author or a person who may answer withdraw an answer to held steps', function () {
    [$thread, , $message] = appQueuedThread();
    $thread->forceFill(['repo' => Repository::factory()->create()->slug])->save();
    $message->forceFill(['answers_hold_ids' => ['1']])->save();

    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], phoneHeadersFor(User::factory()->create()))
        ->assertStatus(403)->assertJsonPath('error', 'not_your_message');

    expect(PendingSteeringMessage::find($message->id))->not->toBeNull();
});

it('lets a share recipient change and withdraw queued messages', function () {
    [$thread, $owner, $message] = appQueuedThread();
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    $headers = phoneHeadersFor($recipient);

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['mode' => 'queue'], $headers)->assertOk();
    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertNoContent();
});

it('asks to try again when the lock cannot be taken in time', function () {
    [$thread, $user, $message] = appQueuedThread();
    $headers = phoneHeadersFor($user);
    $lockTimeout = fn () => throw tap(new QueryException('mysql', 'select 1', [], new PDOException('Lock wait timeout exceeded')), fn ($exception) => $exception->errorInfo = [null, 1205, 'Lock wait timeout exceeded']);
    PendingSteeringMessage::updating($lockTimeout);
    PendingSteeringMessage::deleting($lockTimeout);
    $busy = ['error' => 'unavailable', 'message' => 'Yak is busy with this conversation. Try again in a few seconds.'];

    $this->patchJson(appQueuedPath($thread, $message->uuid), ['text' => 'new'], $headers)->assertStatus(503)->assertExactJson($busy);
    $this->deleteJson(appQueuedPath($thread, $message->uuid), [], $headers)->assertStatus(503)->assertExactJson($busy);
});
