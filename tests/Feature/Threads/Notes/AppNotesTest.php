<?php

use App\Enums\NoteState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadNotesData;
use App\Http\Resources\ThreadRecapData;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/NoteTestHelpers.php';

beforeEach(fn () => Queue::fake([CaptureAppNoteScreenshotJob::class]));

it('stores one person\'s app notes with their element and app, and nothing multiplayer', function () {
    [$thread, $priya] = appNotesWorld();

    postNote($thread, $priya, appNotePayload())->assertCreated();
    postNote($thread, $priya, appNotePayload(['anchor' => ['app' => 'api']]))->assertCreated();

    [$note, $onApi] = ThreadNote::query()->orderBy('number')->get()->all();
    $listed = ThreadNotesData::for($thread->refresh(), $priya)['notes'];

    expect($note->surface->value)->toBe('app')
        ->and($note->state)->toBe(NoteState::Ready)
        ->and($note->anchor)->toBe([
            'path' => '/contacts/northwind',
            'selector' => 'body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)',
            'tag' => 'li',
            'text' => 'Call with Marta Visser',
            'elementPath' => 'body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)',
            'frameWidth' => 1280,
            'rect' => ['x' => 40.5, 'y' => 320, 'width' => 600, 'height' => 48],
            'screenshotAttachmentId' => null,
        ])
        ->and($note->appAnchor()['app'])->toBeNull()
        ->and($onApi->anchor['app'])->toBe('api')
        ->and(array_column(array_column($listed, 'anchor'), 'app'))->toBe([null, 'api'])
        ->and(array_column($listed, 'author'))->toBe([null, null])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->count())->toBe(0)
        ->and(DB::table('thread_participants')->where('thread_id', $thread->id)->count())->toBe(1)
        ->and($thread->shared_work_started_at)->toBeNull()
        ->and(collect(ThreadRecapData::for($thread, $priya, [])['items'] ?? [])->where('kind', 'note')->count())->toBe(0);
    Queue::assertPushed(CaptureAppNoteScreenshotJob::class, 2);
    Queue::assertPushed(CaptureAppNoteScreenshotJob::class, fn (CaptureAppNoteScreenshotJob $job): bool => $job->noteId === $note->id);
});

it('refuses unsafe paths and a malformed frame width, rectangle, tag or selector', function () {
    [$thread, $priya] = appNotesWorld();
    $refused = [
        'another host' => [['path' => '//other.test/x'], 'anchor.path'],
        'backslash host' => [['path' => '/\\other.test'], 'anchor.path'],
        'tab' => [['path' => "/a\tb"], 'anchor.path'],
        'newline' => [['path' => "/a\nb"], 'anchor.path'],
        'relative path' => [['path' => 'x/y'], 'anchor.path'],
        'empty path' => [['path' => ''], 'anchor.path'],
        'path too long' => [['path' => '/' . str_repeat('a', 1024)], 'anchor.path'],
        'frame too narrow' => [['frameWidth' => 199], 'anchor.frameWidth'],
        'frame too wide' => [['frameWidth' => 4001], 'anchor.frameWidth'],
        'forged tag' => [['tag' => 'div onclick=x'], 'anchor.tag'],
        'negative rectangle' => [['rect' => ['x' => -1, 'y' => 0, 'width' => 1, 'height' => 1]], 'anchor.rect.x'],
        'huge selector' => [['selector' => str_repeat('a', 1025)], 'anchor.selector'],
    ];

    foreach ($refused as [$anchor, $errorKey]) {
        postNote($thread, $priya, appNotePayload(['anchor' => $anchor]))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
    }

    expect(ThreadNote::query()->count())->toBe(0);

    postNote($thread, $priya, appNotePayload(['anchor' => ['path' => '/' . str_repeat('a', 1023), 'frameWidth' => 200]]))->assertCreated();
    postNote($thread, $priya, appNotePayload(['anchor' => ['frameWidth' => 4000]]))->assertCreated();
});

it('sends app notes to Claude with their page and element, and marks them done with the turn', function () {
    [$thread, $priya] = appNotesWorld();
    postNote($thread, $priya, appNotePayload())->assertCreated();
    postNote($thread, $priya, appNotePayload(['anchor' => ['text' => '', 'tag' => 'button']]))->assertCreated();

    sendNotes($thread, $priya)->assertOk();

    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $prompt = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', $run->prompt_uuid)->sole();
    $card = collect(ThreadMessagesData::for($thread->refresh(), $priya))->pluck('noteSet')->filter()->first()['notes'][0];

    expect($run->prompt)->toContain('1. Priya Nair, on the running app at page /contacts/northwind, at the li element body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2) "Call with Marta Visser": Show who logged each call.')
        ->and($prompt->text)->toBe("Notes for Yak\n1. Running app /contacts/northwind, “Call with Marta Visser”: Show who logged each call.\n2. Running app /contacts/northwind, button element: Show who logged each call.")
        ->and($card)->toMatchArray(['number' => 1, 'surface' => 'app', 'path' => '/contacts/northwind', 'side' => 'file', 'startLine' => 0, 'endLine' => 0, 'where' => 'Running app · “Call with Marta Visser”', 'quote' => 'Call with Marta Visser', 'body' => 'Show who logged each call.']);

    finishRecapTurn($thread, ThreadTurns::activeTurn($thread->refresh()), 'Done.');

    expect(ThreadNote::query()->pluck('state')->all())->toBe([NoteState::Done, NoteState::Done]);
});

it('gives an app note back when its turn is stopped or fails', function () {
    [$thread, $priya] = appNotesWorld();
    postNote($thread, $priya, appNotePayload())->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    app(ThreadTurns::class)->stop($thread->refresh(), $priya);
    $note = ThreadNote::query()->sole();

    expect($note->state)->toBe(NoteState::Ready);

    sendNotes($thread->refresh(), $priya)->assertOk();
    $failed = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();

    expect($note->refresh()->state)->toBe(NoteState::Sent);

    app(ThreadNotes::class)->settleAtTurnEnd($failed, TurnState::Failed);

    expect($note->refresh()->state)->toBe(NoteState::Ready);
});

it('lists app notes with their screenshot address in a fixed number of queries', function () {
    [$thread, $priya] = appNotesWorld();
    $anchor = appNotePayload()['anchor'];
    $note = fn (int $number, ?int $screenshot) => ThreadNote::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $priya->id, 'number' => $number, 'surface' => 'app', 'anchor' => $anchor + ['screenshotAttachmentId' => $screenshot]]);
    $note(1, 77);
    $thread->forceFill(['last_note_number' => 3])->save();
    [$one, $oneQueries] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));
    $note(2, null);
    $note(3, 78);
    [$many, $manyQueries] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($one['notes'][0]['anchor'])->toBe([
        'app' => null,
        'path' => '/contacts/northwind',
        'selector' => 'body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)',
        'tag' => 'li',
        'text' => 'Call with Marta Visser',
        'frameWidth' => 1280,
        'screenshotUrl' => TaskAttachment::urlFor(77),
    ])
        ->and($many['notes'])->toHaveCount(3)
        ->and($many['notes'][1]['anchor']['screenshotUrl'])->toBeNull()
        ->and($manyQueries)->toBe($oneQueries);
});

it('the recap names the running app', function () {
    [$thread, $priya, $jonas] = recapWorld();
    config(['yak.threads.app_notes' => true]);
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    postNote($thread, $jonas, appNotePayload(['body' => 'Show who logged it.']))->assertCreated();

    $items = collect(ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread))['items'])->where('kind', 'note')->values();

    expect($items)->toHaveCount(1)->and($items[0]['text'])->toBe('left a note on the running app: “Show who logged it.”');
});

it("a second person's first app note starts shared work and shows both names", function () {
    [$thread, $priya, $jonas] = appNotesWorld();
    postNote($thread, $priya, appNotePayload())->assertCreated();

    expect($thread->refresh()->shared_work_started_at)->toBeNull();

    postNote($thread, $jonas, appNotePayload())->assertCreated();

    $names = array_map(fn (array $note): ?string => $note['author']['name'] ?? null, ThreadNotesData::for($thread->refresh(), $priya)['notes']);

    expect($thread->shared_work_started_at)->not->toBeNull()
        ->and($names)->toBe(['Priya Nair', 'Jonas Lund']);
});
