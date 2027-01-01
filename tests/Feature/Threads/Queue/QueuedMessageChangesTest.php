<?php

use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\SteeringDelivery;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/QueueRewriteHelpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

/**
 * Ada's message waits behind a running turn. Priya is a teammate.
 */
function queueRewriteAdaWaits(string $source = 'thread', string $text = 'Then update the docs'): array
{
    queueRewriteFakes();
    [$thread, $run, $task] = queueRewriteThread();
    [$ada, $priya] = [queueRewritePerson('Ada Author'), queueRewritePerson('Priya Nair')];
    $message = queueRewriteMessage($task, $text, $ada, $source);

    return compact('thread', 'run', 'task', 'ada', 'priya', 'message');
}

function queueRewriteDelivered(TaskRun $run, PendingSteeringMessage $message): void
{
    ThreadTurnMessage::query()->create([
        'task_run_id' => $run->id,
        'uuid' => (string) Str::uuid(),
        'kind' => TurnMessageKind::Steer,
        'state' => TurnMessageState::Sent,
        'text' => $message->text,
        'pending_steering_message_id' => $message->id,
    ]);
}

it('shows a waiting message on the thread page with the queue above the composer', function () {
    $this->withoutVite();
    ['thread' => $thread, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits();

    $this->actingAs($ada)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('queuedMessages', 1)
        ->where('queuedMessages.0.id', $message->id)
        ->where('queuedMessages.0.text', 'Then update the docs')
        ->where('queuedMessages.0.mode', 'queue')
        ->where('queuedMessages.0.canEditText', true)
        ->where('queue.state', 'working'));

    // The queue list is for the web page only.
    $this->getJson(appThreadPath($thread), phoneHeadersFor($ada))->assertOk()->assertJsonMissingPath('queuedMessages');
});

it('lets the author change the text and records no action for it', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits();

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'Then update the README'])
        ->assertRedirect(route('threads.show', $thread));

    expect($message->fresh()->text)->toBe('Then update the README')
        ->and($message->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and(queueRewriteActions($thread))->toBe([]);

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => ''])->assertSessionHasErrors('text');
    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), [])->assertSessionHasErrors('mode');

    expect($message->fresh()->text)->toBe('Then update the README');
});

it('refuses a teammate who changes the text of another person\'s message, on the web and in the app', function () {
    ['thread' => $thread, 'priya' => $priya, 'message' => $message] = queueRewriteAdaWaits();
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();

    $this->actingAs($priya)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'hijacked'])
        ->assertSessionHas('error', QueuedMessages::NOT_YOUR_MESSAGE_SENTENCE);
    $this->patchJson(appThreadPath($thread, "/queued-messages/{$message->uuid}"), ['text' => 'hijacked'], phoneHeadersFor($priya))->assertForbidden();

    expect($message->fresh()->text)->toBe('Then update the docs');
});

it('refuses a text change of a channel message even from the person it belongs to, but switches its mode', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits('slack');
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'rewritten'])
        ->assertSessionHas('error', QueuedMessages::NOT_YOUR_MESSAGE_SENTENCE);
    $this->patchJson(appThreadPath($thread, "/queued-messages/{$message->uuid}"), ['text' => 'rewritten'], phoneHeadersFor($ada))->assertForbidden();
    $this->flushSession();
    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])->assertSessionMissing('error');

    expect($message->fresh()->text)->toBe('Then update the docs')
        ->and($message->fresh()->mode)->toBe(SteeringMode::Queue);
});

it('records who steered another person\'s message into the turn and who queued it again', function () {
    ['thread' => $thread, 'priya' => $priya, 'ada' => $ada, 'message' => $message, 'task' => $task] = queueRewriteAdaWaits();

    $this->actingAs($priya)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])->assertRedirect();

    expect($message->fresh()->mode)->toBe(SteeringMode::Steer);

    $waiting = queueRewriteMessage($task, 'Also tidy the changelog', $ada, mode: SteeringMode::Steer);
    $this->actingAs($priya)->patch(route('threads.queued-messages.update', [$thread, $waiting->id]), ['mode' => 'queue'])->assertRedirect();

    [$steered, $queued] = queueRewriteActions($thread);

    expect($waiting->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and($steered['kind'])->toBe('queue.steered')
        ->and($steered['actor']['name'])->toBe('Priya Nair')
        ->and($steered['forPerson'])->toMatchArray(['id' => $ada->id, 'name' => 'Ada Author'])
        ->and($steered['text'])->toBe('Then update the docs')
        ->and($queued['kind'])->toBe('queue.queued');
});

it('keeps a switch to steer queued, and announces nothing, when no turn can take it', function () {
    ['thread' => $thread, 'priya' => $priya, 'message' => $message] = queueRewriteAdaWaits();
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();

    $this->actingAs($priya)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])
        ->assertRedirect(route('threads.show', $thread));

    expect($message->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and(ThreadTurnMessage::query()->count())->toBe(0)
        ->and(queueRewriteActions($thread))->toBe([]);
});

it('says that the server does not answer when a message with a file is steered, and keeps it queued', function () {
    ['thread' => $thread, 'priya' => $priya, 'message' => $message] = queueRewriteAdaWaits();
    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andThrow(new SandboxServerUnreachable(SandboxServerUnreachable::SENTENCE));

    $this->actingAs($priya)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'steer'])
        ->assertRedirect()->assertSessionHas('error', SandboxServerUnreachable::SENTENCE);

    expect($message->fresh()->mode)->toBe(SteeringMode::Queue)->and(queueRewriteActions($thread))->toBe([]);
});

it('records who removed another person\'s message, with its first 80 characters, and answers a second removal', function () {
    ['thread' => $thread, 'priya' => $priya, 'message' => $message] = queueRewriteAdaWaits(text: str_repeat('é', 100));

    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertSessionMissing('error');
    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);

    $actions = queueRewriteActions($thread);

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and($actions)->toHaveCount(1)
        ->and($actions[0]['kind'])->toBe('queue.removed')
        ->and($actions[0]['actor']['name'])->toBe('Priya Nair')
        ->and($actions[0]['forPerson']['name'])->toBe('Ada Author')
        ->and($actions[0]['text'])->toBe(str_repeat('é', 80));
});

it('records no action when a person removes their own message', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits();

    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect(route('threads.show', $thread));

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(queueRewriteActions($thread))->toBe([]);
});

it('records no action when the only person of a thread removes a channel reply', function () {
    queueRewriteFakes();
    [$thread, , $task] = queueRewriteThread(shared: false);
    $message = queueRewriteMessage($task, 'from slack', source: 'slack');

    $this->actingAs(queueRewritePerson('Ada Author'))->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(queueRewriteActions($thread))->toBe([]);
});

it('removes a message from the app and records it', function () {
    ['thread' => $thread, 'priya' => $priya, 'message' => $message] = queueRewriteAdaWaits();
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();

    $this->deleteJson(appThreadPath($thread, "/queued-messages/{$message->uuid}"), [], phoneHeadersFor($priya))->assertNoContent();

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(queueRewriteActions($thread)[0]['kind'])->toBe('queue.removed');
});

it('clears the pause only when the last waiting request is removed', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $message, 'task' => $task] = queueRewriteAdaWaits();
    $second = queueRewriteMessage($task, 'Update the readme', $ada);
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();

    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped);

    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $second->id]))->assertRedirect();

    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_at)->toBeNull();
});

it('refuses to change a message that a turn already took', function () {
    ['thread' => $thread, 'run' => $run, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits();
    queueRewriteDelivered($run, $message);

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'too late'])
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->flushSession();
    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);

    expect($message->fresh()->text)->toBe('Then update the docs');
});

it('treats a message of another thread like one that does not exist', function () {
    ['thread' => $thread, 'ada' => $ada] = queueRewriteAdaWaits();
    [, , $otherTask] = queueRewriteThread();
    $foreign = queueRewriteMessage($otherTask, 'Someone else', $ada);

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $foreign->id]), ['text' => 'changed'])
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    $this->flushSession();
    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $foreign->id]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);

    expect($foreign->fresh()->text)->toBe('Someone else');
});

it('answers a queue change on a thread without a task like a delivered message', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(queueRewritePerson('Ada Author'))->delete(route('threads.queued-messages.destroy', [$thread, 5]))
        ->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
});

it('refuses every change on a closed thread, on the web and in the app', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $message] = queueRewriteAdaWaits();
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $path = appThreadPath($thread, "/queued-messages/{$message->uuid}");

    $this->actingAs($ada)->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['text' => 'late'])->assertSessionHas('error');
    $this->flushSession();
    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertSessionHas('error');
    $headers = phoneHeadersFor($ada);
    $this->patchJson($path, ['text' => 'late'], $headers)->assertStatus(409);
    $this->deleteJson($path, [], $headers)->assertStatus(409);

    expect($message->fresh()->text)->toBe('Then update the docs');
});

it('refuses to edit, steer or remove a report between threads of a stack, also for its author', function () {
    ['thread' => $thread, 'ada' => $ada, 'message' => $report] = queueRewriteAdaWaits('stack', 'Result from website');
    $url = route('threads.queued-messages.update', [$thread, $report->id]);

    expect($report->canEditTextBy($ada))->toBeFalse()
        ->and($report->canSteer())->toBeFalse();

    foreach ([['text' => 'changed'], ['mode' => 'steer']] as $change) {
        $this->flushSession();
        $this->actingAs($ada)->patch($url, $change)->assertSessionHas('error', QueuedMessages::STACK_REPORT_SENTENCE);
    }

    $this->flushSession();
    $this->actingAs($ada)->delete(route('threads.queued-messages.destroy', [$thread, $report->id]))
        ->assertSessionHas('error', QueuedMessages::STACK_REPORT_SENTENCE);

    expect($report->fresh()->text)->toBe('Result from website')
        ->and($report->fresh()->mode)->toBe(SteeringMode::Queue);
});
