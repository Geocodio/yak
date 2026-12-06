<?php

use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\NoteState;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * Two notes sent as one set and read by a running turn.
 *
 * @return array{0: Thread, 1: User, 2: TaskRun}
 */
function runningNoteSet(): array
{
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya, notePayload('Use the shared formatDate helper here.'))->assertCreated();
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    return [$thread->refresh(), $priya, ThreadTurns::activeTurn($thread)];
}

function reportNote(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'report_note_outcome', $input));
}

it('marks a note done with its summary', function () {
    [$thread, , $run] = runningNoteSet();

    $result = reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => '  Switched to formatDate.  ']);
    $note = ThreadNote::query()->where('thread_id', $thread->id)->where('number', 1)->sole();

    expect($result->isError)->toBeFalse()->and($result->content)->toBe('Recorded.')
        ->and($note->state)->toBe(NoteState::Done)
        ->and($note->outcome)->toBe('done')
        ->and($note->outcome_summary)->toBe('Switched to formatDate.')
        ->and($note->outcome_task_run_id)->toBe($run->id)
        ->and($note->answered_at)->not->toBeNull()
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->where('number', 2)->sole()->state)->toBe(NoteState::Sent);
});

it('marks a note not done', function () {
    [$thread] = runningNoteSet();

    reportNote($thread, ['note' => 2, 'outcome' => 'not_done', 'summary' => 'The helper does not take that option.']);
    $note = ThreadNote::query()->where('thread_id', $thread->id)->where('number', 2)->sole();

    expect($note->state)->toBe(NoteState::Done)->and($note->outcome)->toBe('not_done')
        ->and($note->outcome_summary)->toBe('The helper does not take that option.');
});

it('refuses a note that is not in the running turn\'s set', function () {
    [$thread, $priya] = runningNoteSet();
    postNote($thread, $priya, notePayload('Later note.', 60, ['let y;']))->assertCreated();

    $ready = reportNote($thread, ['note' => 3, 'outcome' => 'done', 'summary' => 'x']);
    $unknown = reportNote($thread, ['note' => 99, 'outcome' => 'done', 'summary' => 'x']);

    expect($ready->isError)->toBeTrue()->and($ready->content)->toBe('This turn has no note 3.')
        ->and($unknown->isError)->toBeTrue()
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->where('number', 3)->sole()->state)->toBe(NoteState::Ready);
});

it('refuses a note of an earlier set', function () {
    [$thread, $priya, $run] = runningNoteSet();
    TaskRun::query()->whereKey($run->id)->update(['turn_state' => TurnState::Completed]);
    postNote($thread, $priya, notePayload('Second set.', 70, ['let z;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $result = reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'x']);

    expect($result->isError)->toBeTrue()
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->where('number', 1)->sole()->state)->toBe(NoteState::Sent);
});

it('refuses bad input', function (array $input) {
    [$thread] = runningNoteSet();

    $result = reportNote($thread, $input);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Give note as a number from the note set, outcome as done or not_done, and a one-line summary.')
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->where('state', NoteState::Done)->exists())->toBeFalse();
})->with([
    'string note' => [['note' => 'one', 'outcome' => 'done', 'summary' => 'x']],
    'unknown outcome' => [['note' => 1, 'outcome' => 'maybe', 'summary' => 'x']],
    'zero note' => [['note' => 0, 'outcome' => 'done', 'summary' => 'x']],
    'missing summary' => [['note' => 1, 'outcome' => 'done']],
]);

it('answers that no turn is running', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();

    $result = reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'x']);

    expect($result->isError)->toBeTrue()->and($result->content)->toBe('No turn is running.');
});

it('cuts a long summary to 500 characters', function () {
    [$thread] = runningNoteSet();

    reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => str_repeat('a', 900)]);

    expect(mb_strlen(ThreadNote::query()->where('thread_id', $thread->id)->where('number', 1)->sole()->outcome_summary))->toBe(500);
});

it('records the outcome on the earlier thread after /clear carried the set', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $run = app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    expect(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(1);

    TaskRun::query()->whereKey($run->id)->update(['turn_state' => TurnState::Completed]);
    $head = $thread->headTask();
    app(ClaudeAccountResolver::class)->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($thread->claudeAccount, 'sonnet'));
    $newThread = ClearCommand::apply($thread->refresh(), $head);
    $newRun = ThreadTurns::activeTurn($newThread);

    $result = reportNote($newThread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Done after clear.']);
    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect($newRun)->not->toBeNull()
        ->and($result->isError)->toBeFalse()
        ->and($note->state)->toBe(NoteState::Done)
        ->and($note->outcome_task_run_id)->toBe($newRun->id);
});
