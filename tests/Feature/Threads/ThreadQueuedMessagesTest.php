<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/AppApiHelpers.php';

beforeEach(fn () => $this->withoutVite());

/** @return array{0: Thread, 1: User, 2: PendingSteeringMessage} */
function queuedListThread(string $text = 'Then update the docs'): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $author = User::factory()->create(['name' => 'Ada Author']);
    $thread->forceFill(['model' => 'sonnet', 'created_by_user_id' => $author->id, 'owner_user_id' => $author->id])->save();
    app(ThreadParticipants::class)->record($thread, $author);
    $message = app(ThreadTurns::class)->steer($thread, $text, $author, null, source: 'thread', isQueueOnly: true);

    return [$thread, $author, $message];
}

it('lists the undelivered queued messages with what the list needs', function () {
    [$thread, $author, $message] = queuedListThread();

    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('messages', 1)
        ->where('messages.0.id', "queued-message-{$message->id}")
        ->where('messages.0.text', 'Then update the docs')
        ->where('messages.0.mode', 'queue')
        ->where('messages.0.state', 'pending')
        ->where('messages.0.canEditText', true)
        ->where('composer.state', 'working'));
});

it('lets only the author edit the text of a queued message', function () {
    [$thread, , $message] = queuedListThread();
    $teammate = User::factory()->create();

    $this->actingAs($teammate)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('messages.0.canEditText', false));

    $this->actingAs($teammate)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'hijacked'])
        ->assertSessionHas('error', QueuedMessages::NOT_YOUR_MESSAGE_SENTENCE);
    expect($message->fresh()->text)->toBe('Then update the docs');
});

it('switches the mode and edits the text of a queued message', function () {
    [$thread, $author, $message] = queuedListThread();

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'queue', 'text' => 'Then update the README'])
        ->assertRedirect(route('threads.show', $thread));
    expect($message->fresh())->text->toBe('Then update the README')->mode->toBe(SteeringMode::Queue);

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => ''])
        ->assertSessionHasErrors();
    expect($message->fresh()->text)->toBe('Then update the README');
});

it('keeps a switch to steer queued when no turn can take it', function () {
    [$thread, $author, $message] = queuedListThread();
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])
        ->assertRedirect(route('threads.show', $thread));

    expect($message->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$message->id])
        ->and(ThreadTurnMessage::query()->where('pending_steering_message_id', $message->id)->exists())->toBeFalse();
});

it('withdraws a queued message', function () {
    [$thread, $author, $message] = queuedListThread();

    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect(route('threads.show', $thread));

    expect(PendingSteeringMessage::query()->count())->toBe(0);
    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page->has('messages', 0));
});

it('answers a person the private thread is not shared with like a missing thread and keeps the message', function () {
    [$thread, , $message] = queuedListThread();
    $thread->forceFill(['visibility' => 'private'])->save();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'queue'])->assertNotFound();
    $this->actingAs($stranger)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertNotFound();
    $this->actingAs($stranger)->get(route('threads.show', $thread))->assertForbidden();

    expect($message->fresh())->not->toBeNull();
});

it('lets a person the private thread is shared with switch and withdraw a queued message, but not edit the text of another author', function () {
    [$thread, , $message] = queuedListThread();
    $thread->forceFill(['visibility' => 'private'])->save();
    $guest = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    $this->actingAs($guest)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('canDrive', true)
        ->where('messages.0.canEditText', false));
    $this->actingAs($guest)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'queue'])->assertRedirect(route('threads.show', $thread));
    $this->actingAs($guest)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect(route('threads.show', $thread));

    expect($message->fresh())->toBeNull();
});

it('answers a queued message of another thread like one that does not exist', function () {
    [$thread, $author] = queuedListThread();
    [, , $foreign] = queuedListThread('Someone else');

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $foreign->id]), ['mode' => 'queue'])
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $foreign->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, 99999999]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);

    expect($foreign->fresh())->not->toBeNull();
});

it('refuses to change a message that was delivered, with the designed sentence, and leaves the list without it', function () {
    [$thread, $author, $message] = queuedListThread();
    $run = $thread->runs()->latest('id')->firstOrFail();
    ThreadTurnMessage::query()->create([
        'task_run_id' => $run->id,
        'uuid' => $message->uuid,
        'kind' => TurnMessageKind::Steer,
        'state' => TurnMessageState::Sent,
        'text' => $message->text,
        'pending_steering_message_id' => $message->id,
    ]);

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'too late'])
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);

    expect($message->fresh()->text)->toBe('Then update the docs');
    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('messages', 1)
        ->where('messages.0.id', fn ($id) => str_starts_with($id, 'turn-message-')));
});

it('lists a message queued from a channel with its source and lets a driver switch and withdraw it, but not edit its text', function () {
    [$thread, $author] = queuedListThread();
    $slack = PendingSteeringMessage::queueFor($thread->headTask(), 'also bump the changelog', 'slack', authorName: 'Sam');
    $teammate = User::factory()->create();

    $this->actingAs($teammate)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('queuedMessages', 2)
        ->where('queuedMessages.1.id', $slack->id)
        ->where('queuedMessages.1.source', 'slack')
        ->where('queuedMessages.1.sourceLabel', 'Slack')
        ->where('queuedMessages.1.authorName', 'Sam')
        ->where('queuedMessages.1.canSteer', true)
        ->where('queuedMessages.1.canSwitch', true)
        ->where('queuedMessages.1.canRemove', true)
        ->where('queuedMessages.1.canEditText', false)
        ->where('queuedMessages.0.canEditText', false)
        ->where('messages', fn ($messages) => collect($messages)->every(fn ($message) => $message['text'] !== 'also bump the changelog')));

    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();
    $this->actingAs($teammate)->patch(route('threads.queued-messages.update', [$thread, $slack->id]), ['mode' => 'steer'])->assertRedirect();
    expect($slack->fresh()->mode)->toBe(SteeringMode::Queue);

    $this->actingAs($teammate)->patch(route('threads.queued-messages.update', [$thread, $slack->id]), ['text' => 'rewritten'])
        ->assertSessionHas('error', QueuedMessages::NOT_YOUR_MESSAGE_SENTENCE);
    expect($slack->fresh()->text)->toBe('also bump the changelog');

    $this->actingAs($teammate)->delete(route('threads.queued-messages.destroy', [$thread, $slack->id]))->assertRedirect();
    expect(PendingSteeringMessage::query()->whereKey($slack->id)->exists())->toBeFalse();

    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('queuedMessages', 1)
        ->where('queuedMessages.0.canEditText', true));
});

it('lets a person who can drive switch and remove the queued message of another person', function () {
    [$thread, , $message] = queuedListThread();
    $other = User::factory()->create();

    $this->actingAs($other)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'queue'])->assertRedirect();
    $this->actingAs($other)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

    expect(PendingSteeringMessage::query()->count())->toBe(0);
});

it('gives a person the private thread is shared with the list with every action on', function () {
    [$thread] = queuedListThread();
    PendingSteeringMessage::queueFor($thread->headTask(), 'from slack', 'slack');
    $thread->forceFill(['visibility' => 'private'])->save();
    $viewer = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);

    $this->actingAs($viewer)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('queuedMessages', 2)
        ->where('queuedMessages.0.canSwitch', true)
        ->where('queuedMessages.0.canRemove', true)
        ->where('queuedMessages.1.canSwitch', true)
        ->where('queuedMessages.1.canRemove', true));
});

it('answers a channel message of another thread with 404', function () {
    [$thread, $author] = queuedListThread();
    [$other] = queuedListThread('other');
    $foreign = PendingSteeringMessage::queueFor($other->headTask(), 'from slack', 'slack');

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $foreign->id]), ['mode' => 'queue'])
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $foreign->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, 99999999]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
});

it('keeps the web-only queued list out of the app API thread show', function () {
    [$thread, $author] = queuedListThread();
    PendingSteeringMessage::queueFor($thread->headTask(), 'from slack', 'slack');

    $this->getJson(appThreadPath($thread), phoneHeadersFor($author))->assertOk()->assertJsonMissingPath('queuedMessages');
});

it('refuses a text edit of a channel message on the web and app routes, even from the person it maps to, but lets its mode switch', function () {
    [$thread, $author] = queuedListThread();
    $slack = PendingSteeringMessage::queueFor($thread->headTask(), 'from slack', 'slack', authorName: $author->name, authorUserId: $author->id);
    $slack->forceFill(['uuid' => (string) Str::uuid()])->save();
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $slack->id]), ['text' => 'rewritten'])
        ->assertSessionHas('error', QueuedMessages::NOT_YOUR_MESSAGE_SENTENCE);
    $this->patchJson(appThreadPath($thread, "/queued-messages/{$slack->uuid}"), ['text' => 'rewritten'], phoneHeadersFor($author))->assertForbidden();
    expect($slack->fresh()->text)->toBe('from slack');

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $slack->id]), ['mode' => 'steer'])->assertRedirect();
    expect($slack->fresh()->mode)->toBe(SteeringMode::Queue);
    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('queuedMessages', fn ($queued) => collect($queued)->firstWhere('id', $slack->id)['canEditText'] === false));
});

it('keeps the source of a channel reply once it is steered into the turn', function () {
    [$thread, $author] = queuedListThread();
    $slack = PendingSteeringMessage::queueFor($thread->headTask(), 'from slack', 'slack', authorName: 'Sam');
    $slack->forceFill(['uuid' => (string) Str::uuid()])->save();
    $run = $thread->runs()->latest('id')->firstOrFail();
    ThreadTurnMessage::query()->create([
        'task_run_id' => $run->id, 'uuid' => $slack->uuid, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent,
        'text' => $slack->text, 'pending_steering_message_id' => $slack->id,
    ]);

    $this->actingAs($author)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('messages', fn ($messages) => collect($messages)->contains(fn ($message) => $message['text'] === 'from slack'
            && $message['via']['key'] === 'slack' && $message['via']['label'] === 'Slack' && $message['isReply'] === true && $message['authorName'] === 'Sam'))
        ->where('queuedMessages', fn ($queued) => collect($queued)->every(fn ($row) => $row['id'] !== $slack->id)));
});

it('records who removed a queued message', function () {
    [$thread, $author, $message] = queuedListThread(str_repeat('é', 100));
    $other = User::factory()->create(['name' => 'Priya Nair']);

    $this->actingAs($other)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole();
    expect($event->payload['kind'])->toBe('queue.removed')
        ->and($event->payload['actor']['id'])->toBe($other->id)
        ->and($event->payload['forPerson']['id'])->toBe($author->id)
        ->and($event->payload['text'])->toBe(str_repeat('é', 80))
        ->and(PendingSteeringMessage::query()->count())->toBe(0);

});

it('records who switched a queued message to steer and back to queue', function () {
    [$thread, $author, $message] = queuedListThread();
    $other = User::factory()->create(['name' => 'Priya Nair']);

    $this->actingAs($other)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])->assertRedirect();
    $waiting = PendingSteeringMessage::query()->create(['root_task_id' => $message->root_task_id, 'text' => 'Also tidy the changelog', 'source' => 'thread', 'mode' => SteeringMode::Steer, 'author_user_id' => $author->id, 'author_name' => $author->name]);
    $this->actingAs($other)->patch(route('threads.queued-messages.update', [$thread, $waiting->id]), ['mode' => 'queue'])->assertRedirect();

    $events = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get();
    expect($events->pluck('payload.kind')->all())->toBe(['queue.steered', 'queue.queued'])
        ->and($events[0]->payload['actor']['id'])->toBe($other->id)
        ->and($events[0]->payload['forPerson']['id'])->toBe($author->id)
        ->and($events[0]->payload['text'])->toBe('Then update the docs');

});

it('records no action for a text-only edit or for changes to your own message', function () {
    [$thread, $author, $message] = queuedListThread();

    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'Then update the README'])->assertRedirect();
    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])->assertRedirect();
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->exists())->toBeFalse();
});

it('records who removed a queued message from the app', function () {
    [$thread, $author, $message] = queuedListThread();
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();
    $other = User::factory()->create();
    $thread->forceFill(['owner_user_id' => $other->id])->save();

    $this->deleteJson(appThreadPath($thread, "/queued-messages/{$message->uuid}"), [], phoneHeadersFor($other))->assertNoContent();

    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload['kind'])->toBe('queue.removed');
});

it('stores no action when the only person in a thread removes a Slack reply from the queue', function () {
    [$thread] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $person = User::factory()->create();
    $thread->forceFill(['created_by_user_id' => $person->id, 'owner_user_id' => $person->id])->save();
    $slack = PendingSteeringMessage::queueFor($task, 'from slack', 'slack', authorName: 'Sam Example');

    $this->actingAs($person)->delete(route('threads.queued-messages.destroy', [$thread, $slack->id]))->assertRedirect();

    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->exists())->toBeFalse();
});

it('refuses to edit, steer or remove a queued report between threads of a stack, also for its author', function () {
    [$thread, $author] = queuedListThread();
    $report = app(ThreadTurns::class)->steer($thread, 'Result from website', $author, null, source: 'stack', isQueueOnly: true);

    expect($report->canEditTextBy($author))->toBeFalse()->and($report->canSteer())->toBeFalse();
    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $report->id]), ['text' => 'changed'])
        ->assertSessionHas('error', QueuedMessages::STACK_REPORT_SENTENCE);
    $this->actingAs($author)->patch(route('threads.queued-messages.update', [$thread, $report->id]), ['mode' => 'steer'])
        ->assertSessionHas('error', QueuedMessages::STACK_REPORT_SENTENCE);
    $this->actingAs($author)->delete(route('threads.queued-messages.destroy', [$thread, $report->id]))
        ->assertSessionHas('error', QueuedMessages::STACK_REPORT_SENTENCE);

    expect($report->fresh())->text->toBe('Result from website')->mode->toBe(SteeringMode::Queue);
});
