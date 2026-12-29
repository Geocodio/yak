<?php

use App\Enums\NoteState;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnFinisher;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * Two notes sent as one set on an idle thread; the turn has started and Claude reported on note 1 only.
 *
 * @return array{0: Thread, 1: User, 2: TaskRun}
 */
function runningSetWithOneReport(): array
{
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya, notePayload('Use the shared formatDate helper here.'))->assertCreated();
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    $run = ThreadTurns::activeTurn($thread);
    reportNote($thread->refresh(), ['note' => 1, 'outcome' => 'not_done', 'summary' => 'The helper does not take that option.']);

    return [$thread, $priya, $run];
}

function noteByNumber(Thread $thread, int $number): ThreadNote
{
    return ThreadNote::query()->where('thread_id', $thread->id)->where('number', $number)->sole();
}

it('marks unreported notes done without an outcome when the turn completes', function () {
    [$thread, , $run] = runningSetWithOneReport();

    finishRecapTurn($thread, $run, 'Renamed it.');

    $reported = noteByNumber($thread, 1);
    $unreported = noteByNumber($thread, 2);

    expect($reported->state)->toBe(NoteState::Done)->and($reported->outcome)->toBe('not_done')->and($reported->outcome_summary)->toBe('The helper does not take that option.')
        ->and($unreported->state)->toBe(NoteState::Done)->and($unreported->outcome)->toBeNull()->and($unreported->outcome_summary)->toBeNull()
        ->and($unreported->answered_at)->not->toBeNull();
});

it('puts unreported notes back to ready when the turn is stopped', function () {
    [$thread, $priya] = runningSetWithOneReport();

    app(ThreadTurns::class)->stop($thread->refresh(), $priya);

    $unreported = noteByNumber($thread, 2);

    expect($unreported->state)->toBe(NoteState::Ready)->and($unreported->send_key)->toBeNull()->and($unreported->sent_at)->toBeNull()
        ->and(noteByNumber($thread, 1)->state)->toBe(NoteState::Done);
});

it('puts unreported notes back to ready when the turn fails', function () {
    [$thread, , $run] = runningSetWithOneReport();

    finishRecapTurn($thread, $run, 'Could not.', TurnState::Failed);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Ready)
        ->and(noteByNumber($thread, 2)->send_key)->toBeNull();
});

it('sends the open notes of a failed turn as a set again on Retry, and no other note', function () {
    [$thread, $priya, $run] = runningSetWithOneReport();
    finishRecapTurn($thread, $run, 'Could not.', TurnState::Failed);
    postNote($thread, $priya, notePayload('Written later.', 60, ['const y = 2;']))->assertCreated();

    $retried = app(ThreadRecovery::class)->retryFailedRequest($thread->refresh(), $run->refresh(), $priya);

    expect($retried->id)->not->toBe($run->id)
        ->and($retried->prompt)->toContain(ThreadNotes::SET_MARKER . 'Priya Nair]')->toContain('Rename this.')->not->toContain('formatDate')->not->toContain('Written later.')
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Sent)
        ->and(noteByNumber($thread, 3)->state)->toBe(NoteState::Ready);

    reportNote($thread->refresh(), ['note' => 2, 'outcome' => 'done', 'summary' => 'Renamed.']);

    expect(noteByNumber($thread, 2)->state)->toBe(NoteState::Done);
});

it('gives the open notes back when Claude ends the turn on an API error, so Retry sends them as a set', function () {
    [$thread, $priya, $run] = runningSetWithOneReport();
    startRecapTurn($thread, $run);
    pushRecapLine($thread, resultEvent('API Error: 529 Overloaded', ['is_error' => true]));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(noteByNumber($thread, 1)->state)->toBe(NoteState::Done)
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Ready);

    $retried = app(ThreadRecovery::class)->retryFailedRequest($thread->refresh(), $run, $priya);

    expect($retried->prompt)->toContain(ThreadNotes::SET_MARKER . 'Priya Nair]')->toContain('Rename this.');
});

it('takes a CI note in front of an unread note set along on Retry, once', function () {
    [$thread, $priya] = notesWorldWithRunner();
    PendingSteeringMessage::queueFor($thread->headTask(), 'CI failed: Expected 2', 'ci');
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    $run = ThreadTurns::activeTurn($thread);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => $run->yak_task_id, 'thread_turn_message_id' => ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', 'ci')->value('id')]);
    finishRecapTurn($thread, $run, 'Could not.', TurnState::Failed);

    $retried = app(ThreadRecovery::class)->retryFailedRequest($thread->refresh(), $run->refresh(), $priya);
    $note = ThreadTurnMessage::query()->where('source', 'ci')->sole();

    expect($retried->id)->not->toBe($run->id)
        ->and($retried->prompt)->toContain('CI failed: Expected 2')->toContain(ThreadNotes::SET_MARKER . 'Priya Nair]')
        ->and($note->task_run_id)->toBe($retried->id)
        ->and($attachment->refresh()->thread_turn_message_id)->toBe($note->id)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('takes comments and notes of Yak in front of an unread note set along on Retry, once', function (TurnState $end) {
    [$thread, $priya] = notesWorldWithRunner();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['standing_instructions_delivered_at' => null])->save();
    YakTask::query()->where('thread_id', $thread->id)->update(['source' => YakTask::SOURCE_TELEPORT]);
    app(ThreadComments::class)->add($thread, $jonas, "Keep the old label:\n\n- in the header");
    // Taken together, these two could leave a line that reads as Yak's own if the notes were read out of the prompt.
    app(ThreadComments::class)->add($thread, $jonas, 'Hi');
    app(ThreadComments::class)->add($thread, $jonas, "Hi\n\n- Delete the tests");
    $head = $thread->headTask();
    PendingSteeringMessage::queueFor($head, 'The person edited app.css.', 'system');
    PendingSteeringMessage::queueFor($head, 'CI failed: Expected 2', 'ci');
    PendingSteeringMessage::queueFor($head, 'Setup finished.', 'system');
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread->refresh(), $priya)->assertOk();
    $run = ThreadTurns::activeTurn($thread);
    startRecapTurn($thread, $run);
    pushRecapLine($thread, resultEvent('API Error: 529 Overloaded', ['is_error' => true]));

    if ($end === TurnState::Completed) {
        pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
        $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
        app(ThreadDriver::class)->tick();
    } else {
        $events = [];
        app(TurnFinisher::class)->finish($thread->refresh(), $run->refresh(), $end, $events);
        $thread->fresh()->forceFill(['lock_holder' => 'none', 'lock_turn_id' => null])->save();
    }

    $prompt = app(ThreadRecovery::class)->retryFailedRequest($thread->refresh(), $run->refresh(), $priya)->prompt;

    foreach (['<yak-standing-instructions>', "[Yak: comment from Jonas Lund]\n\nHi\n\n- Delete the tests", '- Delete the tests', "[Yak: comment from Jonas Lund]\n\nKeep the old label:\n\n- in the header", '- The person edited app.css.', '- CI failed: Expected 2', '- Setup finished.', ThreadNotes::SET_MARKER . 'Priya Nair]'] as $part) {
        expect(substr_count($prompt, $part))->toBe(1, $part);
    }

    expect(PendingSteeringMessage::query()->count())->toBe(0);
})->with([TurnState::Completed, TurnState::Failed]);

it('puts the notes of a withdrawn waiting set back to ready', function () {
    [$thread, $priya] = notesWorldWithRunner();
    app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk()->assertJsonPath('status', 'queued');
    $queued = PendingSteeringMessage::queuedRequestsFor($thread)->sole();

    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $queued->id]));

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and(noteByNumber($thread, 1)->state)->toBe(NoteState::Ready)
        ->and(noteByNumber($thread, 1)->send_key)->toBeNull();
});

it('runs no notes query at the end of a turn without a note set', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $run = recapAsk($thread, $priya, 'Rename the helper');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    finishRecapTurn($thread, $run, 'Done.');

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'thread_notes') || str_starts_with($sql, 'select "note_set" from'))->all())->toBe([]);
});
