<?php

use App\Http\Resources\ThreadSharedFilesData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

/**
 * @return array{0: list<array<string, mixed>>, 1: int}
 */
function sharedFilesWithQueryCount(Thread $thread): array
{
    return countingQueries(fn (): array => ThreadSharedFilesData::for($thread->refresh()));
}

/**
 * Each person's name in an askedBy list.
 *
 * @param  list<array{name: string}>  $people
 * @return list<string>
 */
function namesOf(array $people): array
{
    return array_column($people, 'name');
}

/**
 * Priya sends her note and Jonas's as one request; the run starts, saves the next version of the file and ends.
 */
function answerNotesWithVersion(Thread $thread, User $priya, User $jonas, string $html, array $files = []): TaskRun
{
    postNote($thread->refresh(), $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    postNote($thread->refresh(), $jonas, notePayload('And this.', 50, ['const y = 2;']))->assertCreated();
    sendNotes($thread->refresh(), $priya)->assertOk();
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread->refresh(), $run);
    collectSharedFiles($thread->refresh(), $files === [] ? ['board.html' => $html] : $files, $run);
    finishRecapTurn($thread->refresh(), $run, 'Done.');

    return $run;
}

it('gives the first version whose bytes Yak keeps', function () {
    [$thread, , $file] = sharedFileNotesWorld();

    $files = ThreadSharedFilesData::for($thread);

    expect($files)->toHaveCount(1)
        ->and($files[0]['keptFromVersion'])->toBe(1);

    $file->forceFill(['kept_from_version' => null])->save();

    expect(ThreadSharedFilesData::for($thread)[0]['keptFromVersion'])->toBeNull();
});

it('names the authors of the notes a run answered on that version', function () {
    [$thread, $priya] = sharedFileNotesWorld();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);

    answerNotesWithVersion($thread, $priya, $jonas, str_replace('Harbor Supply', 'Harbor Goods', (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'))));

    $file = ThreadSharedFilesData::for($thread->refresh())[0];

    expect($file['versions'])->toHaveCount(1)
        ->and(namesOf($file['versions'][0]['askedBy']))->toBe(['Priya Nair', 'Jonas Lund'])
        ->and(namesOf($file['askedBy']))->toBe(['Priya Nair', 'Jonas Lund']);
});

it('alone, runs no query for who asked and names nobody', function () {
    [$thread, $priya] = sharedFileNotesWorld();
    [, $before] = sharedFilesWithQueryCount($thread);

    postNote($thread->refresh(), $priya, notePayload())->assertCreated();
    sendNotes($thread->refresh(), $priya)->assertOk();
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread->refresh(), $run);
    collectSharedHtml($thread->refresh(), 'Changed board', 'board.html', $run);
    finishRecapTurn($thread->refresh(), $run, 'Done.');

    [$files, $after] = sharedFilesWithQueryCount($thread);

    expect($thread->refresh()->hasSharedWork())->toBeFalse()
        ->and($after)->toBe($before)
        ->and($files[0]['versions'])->toHaveCount(1)
        ->and($files[0]['askedBy'])->toBe([]);
});

it('builds the files in a fixed number of queries', function () {
    [$small, $priya] = sharedFileNotesWorld();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    answerNotesWithVersion($small, $priya, $jonas, 'one');
    [, $smallCount] = sharedFilesWithQueryCount($small);

    [$large, $elena] = sharedFileNotesWorld();
    Storage::fake('artifacts');
    $names = array_map(fn (int $index): string => "report-{$index}.html", range(1, 6));
    collectSharedFiles($large, array_fill_keys($names, '<h1>Report</h1>'));

    foreach (range(1, 4) as $round) {
        $files = array_fill_keys($names, "<h1>Report round {$round}</h1>");
        answerNotesWithVersion($large, $elena, $jonas, '', $files);
    }

    [$files, $largeCount] = sharedFilesWithQueryCount($large);

    expect(count($files))->toBe(7)
        ->and(max(array_map(fn (array $file): int => count($file['versions']), $files)))->toBeGreaterThanOrEqual(4)
        ->and($largeCount)->toBe($smallCount);
});
