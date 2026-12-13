<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../Support/ThreadTurnsHelpers.php';

/**
 * A thread with a running turn and one message waiting in its queue, written by the signed-in person.
 *
 * @return array{0: Thread, 1: User, 2: PendingSteeringMessage}
 */
function threadWithWaitingMessage(string $text = 'add docs afterwards', SteeringMode $mode = SteeringMode::Queue): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $user = User::factory()->create();
    // The runner is still starting, so a message switched to steer waits as a request instead of reaching a turn.
    $thread->forceFill(['model' => 'sonnet', 'runner_state' => RunnerState::Starting, 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();
    $message = app(ThreadTurns::class)->steer($thread, $text, $user, null, source: 'thread', isQueueOnly: true);
    $message->update(['mode' => $mode]);

    return [$thread, $user, $message];
}

it('edits a waiting message and moves it from the list to the conversation once Yak takes it in', function () {
    [$thread, $user, $message] = threadWithWaitingMessage('rename the column', SteeringMode::Steer);
    $this->actingAs($user);

    $page = visit(route('threads.show', $thread))
        ->click("[data-testid=\"queued-message-edit-{$message->id}\"]")
        ->fill("[data-testid=\"queued-message-input-{$message->id}\"]", 'rename the column to slug')
        ->click("[data-testid=\"queued-message-save-{$message->id}\"]")
        ->assertSeeIn("[data-testid=\"queued-message-{$message->id}\"]", 'rename the column to slug');

    expect($message->fresh()->text)->toBe('rename the column to slug');

    ThreadTurnMessage::query()->create([
        'task_run_id' => $thread->runs()->latest('id')->firstOrFail()->id,
        'uuid' => $message->uuid,
        'kind' => TurnMessageKind::Steer,
        'state' => TurnMessageState::Sent,
        'text' => $message->fresh()->text,
        'pending_steering_message_id' => $message->id,
    ]);
    ThreadShowChanged::publish($thread->id);

    $page->assertMissing('[data-testid="thread-queued-messages"]')
        ->assertSeeIn('[data-testid="thread-conversation-scroller"]', 'rename the column to slug')
        ->assertScript('document.querySelector(\'[data-testid="thread-conversation-scroller"]\').innerText.split("rename the column to slug").length - 1', 1)
        ->assertNoJavaScriptErrors();
});
