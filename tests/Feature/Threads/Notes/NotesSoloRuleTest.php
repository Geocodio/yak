<?php

use App\Enums\ThreadSandboxState;
use App\Events\ThreadDiffUpdated;
use App\Listeners\PublishDiffUpdated;
use App\Listeners\RefreshNoteAnchors;
use App\Models\ThreadDiff;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadTurns;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * The statements one call runs, as text.
 *
 * @return list<string>
 */
function statementsOf(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $statements = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $statements;
}

/**
 * No statement reads `thread_notes`, and `note_set` appears only in the one statement a turn end already ran before
 * notes existed (the push recipients of the turn), which now also lists the authors of note sets.
 *
 * @param  list<string>  $statements
 */
function expectNoNotesQuery(array $statements): void
{
    $notes = array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_notes') || (str_contains($sql, 'note_set') && ! str_starts_with(str_replace('`', '"', $sql), 'select "kind", "author_user_id", "note_set" from "thread_turn_messages"'))));

    expect($notes)->toBe([]);
}

/**
 * The key paths of the page props: every top-level key and every key of a message.
 *
 * @return list<string>
 */
function pagePropKeys(Closure $request): array
{
    $keys = [];
    $request()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
        $props = $page->toArray()['props'];
        $keys = array_keys($props);

        foreach ($props['messages'] ?? [] as $message) {
            foreach (array_keys($message) as $key) {
                $keys[] = "messages.{$key}";
            }
        }
    });

    return array_values(array_unique($keys));
}

it('a solo thread without notes runs no notes query on page load, on the notes route, at a turn end and after a diff capture', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets'])->save();
    app()->instance(SandboxManager::class, new FakeSandboxManager);
    $this->actingAs($priya);

    expectNoNotesQuery(statementsOf(fn () => $this->get(route('threads.show', $thread))->assertOk()));
    expectNoNotesQuery(statementsOf(fn () => $this->getJson(route('threads.notes.index', $thread))->assertOk()->assertJsonPath('notes', [])));

    $run = recapAsk($thread->refresh(), $priya, 'Rename the column.');
    expectNoNotesQuery(statementsOf(fn () => finishRecapTurn($thread, $run, 'Renamed it.')));

    $diff = ThreadDiff::query()->where('thread_id', $thread->id)->first() ?? ThreadDiff::factory()->create(['thread_id' => $thread->id]);
    expectNoNotesQuery(statementsOf(fn () => ThreadDiffUpdated::dispatch($thread->refresh(), $diff)));
});

it('a diff capture in a thread without notes queues no notes job and runs the statements it ran before notes existed', function () {
    [$thread] = notesWorld();
    $diff = ThreadDiff::factory()->create(['thread_id' => $thread->id]);

    $withListener = statementsOf(fn () => ThreadDiffUpdated::dispatch($thread->refresh(), $diff));
    Event::forget(ThreadDiffUpdated::class);
    Event::listen(ThreadDiffUpdated::class, PublishDiffUpdated::class);
    $withoutListener = statementsOf(fn () => ThreadDiffUpdated::dispatch($thread->refresh(), $diff));

    expect($withListener)->toBe($withoutListener);

    Event::listen(ThreadDiffUpdated::class, RefreshNoteAnchors::class);
    Queue::fake();
    ThreadDiffUpdated::dispatch($thread->refresh(), $diff);

    Queue::assertNotPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === RefreshNoteAnchors::class);
});

it('a solo person\'s notes store no event, no action and no shared work', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $eventTypes = fn (): array => DB::table('thread_events')->where('thread_id', $thread->id)->orderBy('id')->pluck('type')->all();
    $before = $eventTypes();

    postNote($thread, $priya)->assertCreated();
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    reportNote($thread->refresh(), ['note' => 1, 'outcome' => 'done', 'summary' => 'Used the helper.']);
    $run = ThreadTurns::activeTurn($thread);
    finishRecapTurn($thread, $run, 'Done.');

    $new = array_values(array_diff($eventTypes(), $before));

    expect(array_diff($new, ['entry', 'delta', 'stream.reset', 'block.cut', 'turn', 'thread', 'message.state', 'diff.updated', 'question', 'comment']))->toBe([])
        ->and($new)->not->toContain('action')->not->toContain('notes.changed')
        ->and(DB::table('thread_participants')->where('thread_id', $thread->id)->count())->toBe(1)
        ->and($thread->refresh()->shared_work_started_at)->toBeNull();
});

it('the thread page props are unchanged for a solo thread', function () {
    $keysOfFirstTurn = function (Closure $makeRequest): array {
        [$thread, $priya] = notesWorldWithRunner();
        $makeRequest($thread, $priya);

        return pagePropKeys(fn () => $this->actingAs($priya)->get(route('threads.show', $thread)));
    };

    $plain = $keysOfFirstTurn(fn ($thread, $priya) => recapAsk($thread, $priya, 'Rename the column.'));
    $withNotes = $keysOfFirstTurn(function ($thread, $priya): void {
        postNote($thread, $priya)->assertCreated();
        sendNotes($thread, $priya)->assertOk();
    });

    expect(array_diff($withNotes, $plain))->toBe([])
        ->and(array_diff($plain, $withNotes))->toBe([])
        ->and($plain)->toContain('messages.noteSet');
});
