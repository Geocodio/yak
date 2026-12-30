<?php

use App\DataTransferObjects\ResolvedAccount;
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
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\Notes\NotesToolRouter;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnFinisher;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A run of the thread that read a note set with one new note for each number, as a sent set leaves the database.
 *
 * @param  list<int>  $numbers
 */
function runThatReadNotes(Thread $thread, array $numbers = [1, 2], TurnState $state = TurnState::Running): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $thread->headTask()->id, 'thread_id' => $thread->id, 'turn_state' => $state, 'prompt' => ThreadNotes::SET_MARKER . 'Priya Nair]']);
    $ids = array_map(fn (int $number): int => ThreadNote::factory()->sent()->create(['thread_id' => $thread->id, 'number' => $number])->id, $numbers);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'note_set' => ['notes' => array_map(fn (int $id): array => ['id' => $id], $ids)]]);

    return $run;
}

function noteByNumber(Thread $thread, int $number): ThreadNote
{
    return ThreadNote::query()->where('thread_id', $thread->id)->where('number', $number)->sole();
}

it('records the outcome Claude reports for a note of the running set', function (string $outcome) {
    [$thread] = threadWithTask();
    $run = runThatReadNotes($thread);

    $result = reportNote($thread, ['note' => 1, 'outcome' => $outcome, 'summary' => '  Switched to formatDate.  ']);
    $note = noteByNumber($thread, 1);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Recorded.')
        ->and($note->state)->toBe(NoteState::Done)
        ->and($note->outcome)->toBe($outcome)
        ->and($note->outcome_summary)->toBe('Switched to formatDate.')
        ->and($note->outcome_task_run_id)->toBe($run->id)
        ->and($note->answered_at)->not->toBeNull()
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Sent);

    reportNote($thread, ['note' => 2, 'outcome' => $outcome, 'summary' => str_repeat('a', 900)]);

    expect(noteByNumber($thread, 2)->outcome_summary)->toBe(str_repeat('a', 500));
})->with(['done', 'not_done']);

it('refuses a note that is not in the set of the running turn', function () {
    [$thread] = threadWithTask();
    runThatReadNotes($thread, [1], TurnState::Completed);
    runThatReadNotes($thread, [2]);
    ThreadNote::factory()->create(['thread_id' => $thread->id, 'number' => 3]);

    foreach ([1, 3, 99] as $number) {
        $result = reportNote($thread, ['note' => $number, 'outcome' => 'done', 'summary' => 'x']);

        expect($result->isError)->toBeTrue()->and($result->content)->toBe("This turn has no note {$number}.");
    }

    expect(noteByNumber($thread, 1)->state)->toBe(NoteState::Sent)->and(noteByNumber($thread, 3)->state)->toBe(NoteState::Ready);
});

it('refuses bad input, then a report while no turn is running', function () {
    [$thread] = threadWithTask();
    $good = ['note' => 1, 'outcome' => 'done', 'summary' => 'x'];

    foreach ([['note' => 'one'], ['note' => '1'], ['note' => 0], ['outcome' => 'maybe'], ['summary' => null]] as $bad) {
        $result = reportNote($thread, array_replace($good, $bad));

        expect($result->isError)->toBeTrue()->and($result->content)->toBe(NotesToolRouter::BAD_INPUT_SENTENCE);
    }

    $result = reportNote($thread, $good);

    expect($result->isError)->toBeTrue()->and($result->content)->toBe('No turn is running.');
});

it('records the outcome on the earlier thread after /clear carried the set', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $run = app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    expect(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(1);

    TaskRun::query()->whereKey($run->id)->update(['turn_state' => TurnState::Completed]);
    app(ClaudeAccountResolver::class)->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($thread->claudeAccount, 'sonnet'));
    $newThread = ClearCommand::apply($thread->refresh(), $thread->headTask());
    $newRun = ThreadTurns::activeTurn($newThread);

    $result = reportNote($newThread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Done after clear.']);

    expect($result->isError)->toBeFalse()
        ->and(noteByNumber($thread, 1)->state)->toBe(NoteState::Done)
        ->and(noteByNumber($thread, 1)->outcome_task_run_id)->toBe($newRun->id);
});

it('gives the unreported notes back when a turn ends without completing cleanly', function (TurnState $to, ?array $lastResult) {
    [$thread] = threadWithTask();
    $run = runThatReadNotes($thread);
    reportNote($thread, ['note' => 1, 'outcome' => 'not_done', 'summary' => 'x']);
    $run->forceFill(['turn_state' => $to, 'last_result_event' => $lastResult])->save();

    app(ThreadNotes::class)->settleAtTurnEnd($run, $to);

    expect(noteByNumber($thread, 1)->state)->toBe(NoteState::Done)
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Ready)
        ->and(noteByNumber($thread, 2)->send_key)->toBeNull()
        ->and(noteByNumber($thread, 2)->sent_at)->toBeNull();
})->with([
    'failed' => [TurnState::Failed, null],
    'stopped' => [TurnState::Interrupted, null],
    'completed on an error of the API' => [TurnState::Completed, ['is_error' => true]],
]);

it('marks unreported notes done without an outcome when the turn completes', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $run = runThatReadNotes($thread);
    $run->forceFill(['prompt_uuid' => (string) str()->uuid()])->save();
    reportNote($thread->refresh(), ['note' => 1, 'outcome' => 'not_done', 'summary' => 'The helper does not take that option.']);

    finishRecapTurn($thread, $run, 'Renamed it.');

    $unreported = noteByNumber($thread, 2);

    expect(noteByNumber($thread, 1)->outcome)->toBe('not_done')
        ->and(noteByNumber($thread, 1)->outcome_summary)->toBe('The helper does not take that option.')
        ->and($unreported->state)->toBe(NoteState::Done)
        ->and($unreported->outcome)->toBeNull()
        ->and($unreported->outcome_summary)->toBeNull()
        ->and($unreported->answered_at)->not->toBeNull();
});

it('sends only the open notes of a failed turn as a set again on Retry', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $run = runThatReadNotes($thread, [1, 2], TurnState::Failed);
    noteByNumber($thread, 1)->forceFill(['state' => NoteState::Done, 'body' => 'Already answered.'])->save();
    noteByNumber($thread, 2)->forceFill(['state' => NoteState::Ready, 'send_key' => null, 'body' => 'Rename this.'])->save();
    ThreadNote::factory()->create(['thread_id' => $thread->id, 'number' => 3, 'body' => 'Written later.']);

    $retried = app(ThreadRecovery::class)->retryFailedRequest($thread->refresh(), $run, $priya);

    expect($retried->id)->not->toBe($run->id)
        ->and($retried->prompt)->toContain(ThreadNotes::SET_MARKER . 'Priya Nair]')->toContain('Rename this.')
        ->and($retried->prompt)->not->toContain('Already answered.')
        ->and($retried->prompt)->not->toContain('Written later.')
        ->and(noteByNumber($thread, 2)->state)->toBe(NoteState::Sent)
        ->and(noteByNumber($thread, 3)->state)->toBe(NoteState::Ready);

    reportNote($thread->refresh(), ['note' => 2, 'outcome' => 'done', 'summary' => 'Renamed.']);

    expect(noteByNumber($thread, 2)->state)->toBe(NoteState::Done);
});

it('gives the open notes back when Claude ends the turn on an API error, so Retry sends them as a set', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    $run = ThreadTurns::activeTurn($thread);
    startRecapTurn($thread, $run);
    pushRecapLine($thread, resultEvent('API Error: 529 Overloaded', ['is_error' => true]));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(noteByNumber($thread, 1)->state)->toBe(NoteState::Ready);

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

it('runs no query at the end of a turn that read no note set', function () {
    $run = TaskRun::factory()->make(['prompt' => 'Rename the helper']);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    app(ThreadNotes::class)->settleAtTurnEnd($run, TurnState::Completed);

    expect($queries)->toBe(0);
});
