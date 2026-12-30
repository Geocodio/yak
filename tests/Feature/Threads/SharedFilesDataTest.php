<?php

use App\Http\Resources\ThreadSharedFilesData;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(function () {
    $this->thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
});

/** A finished run on the thread that $requester asked for, with the turn event the page lists it by. */
function sharedFileRun(Thread $thread, YakTask $task, int $sequence, User $requester, ?array $noteAuthors = null): TaskRun
{
    // Each run at its own time, as on a real thread.
    test()->travel(1)->minutes();
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now()]);
    $notes = $noteAuthors === null ? null : ['notes' => array_map(fn (User $author): array => ['authorUserId' => $author->id, 'authorName' => $author->name], $noteAuthors)];
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $requester->id, 'author_name' => $requester->name, 'note_set' => $notes]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

function sharedDataFile(YakTask $task, ?TaskRun $run = null, string $name = 'report.html'): Artifact
{
    return Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id, 'task_run_id' => $run?->id]);
}

/** @return list<string> */
function askedByNames(array $people): array
{
    return array_column($people, 'name');
}

it('gives the first version whose bytes Yak keeps', function () {
    $file = sharedDataFile($this->task);
    $file->update(['kept_from_version' => 2]);

    expect(ThreadSharedFilesData::for($this->thread)[0]['keptFromVersion'])->toBe(2);

    $file->update(['kept_from_version' => null]);

    expect(ThreadSharedFilesData::for($this->thread)[0]['keptFromVersion'])->toBeNull();
});

it('names the requester, the steerers and the note authors of the run of each version', function () {
    $first = sharedFileRun($this->thread, $this->task, 1, $this->jonas);
    $second = sharedFileRun($this->thread, $this->task, 2, $this->priya);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $second->id, 'author_user_id' => $this->jonas->id, 'author_name' => 'Jonas Lund', 'text' => 'Bigger']);
    $third = sharedFileRun($this->thread, $this->task, 3, $this->priya, [$this->priya, $this->jonas]);
    $file = sharedDataFile($this->task, $first);
    $file->versions()->create(['version' => 2, 'content_hash' => 'a', 'task_run_id' => $second->id]);
    sharedDataFile($this->task, $first, 'once.html');
    $noted = sharedDataFile($this->task, $third, 'noted.html');
    $noted->versions()->create(['version' => 2, 'content_hash' => 'b', 'task_run_id' => $third->id]);

    [$report, $once, $answered] = ThreadSharedFilesData::for($this->thread);

    expect(askedByNames($report['versions'][0]['askedBy']))->toBe(['Priya Nair', 'Jonas Lund'])
        ->and(askedByNames($report['askedBy']))->toBe(['Priya Nair', 'Jonas Lund'])
        ->and(askedByNames($report['firstAskedBy']))->toBe(['Jonas Lund'])
        ->and(askedByNames($once['askedBy']))->toBe(['Jonas Lund'])
        ->and($answered['id'])->toBe($noted->public_id)
        ->and(askedByNames($answered['askedBy']))->toBe(['Priya Nair', 'Jonas Lund'])
        ->and(askedByNames($answered['versions'][0]['askedBy']))->toBe(['Priya Nair', 'Jonas Lund']);
});

it('names nobody for a version saved before runs were recorded', function () {
    sharedDataFile($this->task)->versions()->create(['version' => 2, 'content_hash' => 'a']);

    $file = ThreadSharedFilesData::for($this->thread)[0];

    expect($file['askedBy'])->toBe([])
        ->and($file['versions'][0]['askedBy'])->toBe([]);
});

it('runs no query for who asked and names nobody in a thread with one person', function () {
    $this->thread->update(['shared_work_started_at' => null]);
    $file = sharedDataFile($this->task);
    $file->versions()->create(['version' => 2, 'content_hash' => 'a']);
    [, $without] = countingQueries(fn () => ThreadSharedFilesData::for($this->thread->fresh()));

    $run = sharedFileRun($this->thread, $this->task, 1, $this->jonas);
    $file->update(['task_run_id' => $run->id]);
    $file->versions()->update(['task_run_id' => $run->id]);
    [$files, $with] = countingQueries(fn () => ThreadSharedFilesData::for($this->thread->fresh()));

    expect($with)->toBe($without)
        ->and($files[0]['askedBy'])->toBe([])
        ->and($files[0]['versions'][0]['askedBy'])->toBe([]);
});

it('builds the files in a fixed number of queries however many files and versions there are', function () {
    $add = function (string $name, array $sequences): void {
        $file = sharedDataFile($this->task, null, $name);

        foreach ($sequences as $sequence) {
            $run = sharedFileRun($this->thread, $this->task, $sequence, User::factory()->create(), [User::factory()->create()]);
            $file->update(['task_run_id' => $run->id]);
            $file->versions()->create(['version' => $sequence + 1, 'content_hash' => "h{$sequence}", 'task_run_id' => $run->id]);
        }
    };

    $add('first.html', [1]);
    [, $small] = countingQueries(fn () => ThreadSharedFilesData::for($this->thread->fresh()));
    $add('second.html', [2, 3]);
    $add('third.html', [4, 5]);
    [$files, $large] = countingQueries(fn () => ThreadSharedFilesData::for($this->thread->fresh()));

    expect($files)->toHaveCount(3)
        ->and($large)->toBe($small);
});
