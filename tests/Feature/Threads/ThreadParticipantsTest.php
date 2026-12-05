<?php

use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\Support\Backfills\BackfillThreadParticipants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('records the first person without marking the thread as shared', function () {
    $thread = Thread::factory()->create();
    app(ThreadParticipants::class)->record($thread, $first = User::factory()->create());

    expect($thread->refresh()->shared_work_started_at)->toBeNull()
        ->and(app(ThreadParticipants::class)->positionOf($thread, $first))->toBe(1);
});

it('marks the thread as shared when a second person acts', function () {
    $thread = Thread::factory()->create();
    $participants = app(ThreadParticipants::class);
    $participants->record($thread, User::factory()->create(), now()->subHour());
    $participants->record($thread, $second = User::factory()->create(), $at = now()->startOfSecond());
    $isDirty = $thread->isDirty('shared_work_started_at');

    expect($thread->refresh()->shared_work_started_at->equalTo($at))->toBeTrue()
        ->and($participants->positionOf($thread, $second))->toBe(2)
        ->and($thread->hasSharedWork())->toBeTrue()
        ->and($isDirty)->toBeFalse();
});

it('keeps the first shared moment and the positions when people act again', function () {
    $thread = Thread::factory()->create();
    $participants = app(ThreadParticipants::class);
    [$first, $second, $third] = User::factory()->count(3)->create()->all();

    $participants->record($thread, $first, now()->subHours(3));
    $participants->record($thread, $second, $sharedAt = now()->subHours(2)->startOfSecond());
    $participants->record($thread, $first, now()->subHour());
    $participants->record($thread, $third, now());

    expect($thread->refresh()->shared_work_started_at->equalTo($sharedAt))->toBeTrue()
        ->and($participants->positionOf($thread, $first))->toBe(1)
        ->and($participants->positionOf($thread, $second))->toBe(2)
        ->and($participants->positionOf($thread, $third))->toBe(3)
        ->and(ThreadParticipant::query()->where('thread_id', $thread->id)->count())->toBe(3);
});

it('ignores a person without a Yak account', function () {
    $thread = Thread::factory()->create();

    app(ThreadParticipants::class)->record($thread, null);

    expect(ThreadParticipant::query()->count())->toBe(0)
        ->and(app(ThreadParticipants::class)->positionOf($thread, null))->toBeNull();
});

it('gives two people who act at the same moment different positions', function () {
    $thread = Thread::factory()->create();
    $participants = app(ThreadParticipants::class);
    $participants->record($thread, User::factory()->create());

    $at = now();
    $participants->record($thread, $second = User::factory()->create(), $at);
    $participants->record($thread, $third = User::factory()->create(), $at);

    expect($participants->positionOf($thread, $second))->toBe(2)
        ->and($participants->positionOf($thread, $third))->toBe(3);
});

it('keeps one row when the person already has one by the time it records', function () {
    $thread = Thread::factory()->create();
    $participants = app(ThreadParticipants::class);
    $person = User::factory()->create();
    $participants->record($thread, $person);

    ThreadParticipant::query()->where('thread_id', $thread->id)->delete();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $person->id, 'position' => 1]);

    DB::transaction(fn () => $participants->record($thread, $person));

    expect(ThreadParticipant::query()->where('thread_id', $thread->id)->count())->toBe(1);
});

it('does not hand out a position that is already taken', function () {
    $thread = Thread::factory()->create();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'position' => 1]);

    expect(fn () => ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'position' => 1]))->toThrow(QueryException::class);
});

it('backfills participants from earlier runs and marks old shared threads', function () {
    $thread = Thread::factory()->create();
    $soloThread = Thread::factory()->create();
    [$priya, $jonas] = User::factory()->count(2)->create()->all();

    TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $jonas->id, 'started_at' => now()->subDays(2)]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $priya->id, 'started_at' => now()->subDay()]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $jonas->id, 'started_at' => now()]);
    TaskRun::factory()->create(['thread_id' => $soloThread->id, 'driver_user_id' => $priya->id, 'started_at' => now()]);

    $unattributedThread = Thread::factory()->create();
    TaskRun::factory()->create(['thread_id' => $unattributedThread->id, 'driver_user_id' => $priya->id, 'started_at' => now()]);
    TaskRun::factory()->create(['thread_id' => $unattributedThread->id, 'driver_user_id' => null, 'started_at' => now()]);

    (new BackfillThreadParticipants)->run();

    $jonasRow = ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $jonas->id)->first();
    expect($jonasRow->first_acted_at->equalTo(TaskRun::query()->where('thread_id', $thread->id)->where('driver_user_id', $jonas->id)->min('started_at')))->toBeTrue()
        ->and(ThreadParticipant::query()->where('thread_id', $unattributedThread->id)->count())->toBe(1)
        ->and($unattributedThread->refresh()->shared_work_started_at)->toBeNull();

    $participants = app(ThreadParticipants::class);
    expect($participants->positionOf($thread, $jonas))->toBe(1)
        ->and($participants->positionOf($thread, $priya))->toBe(2)
        ->and($participants->positionOf($soloThread, $priya))->toBe(1)
        ->and($thread->refresh()->shared_work_started_at)->not->toBeNull()
        ->and($soloThread->refresh()->shared_work_started_at)->toBeNull();
});

it('marks the run in which the second person arrives with the start of that run', function () {
    require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->byDefault();
    [$thread, $task] = threadWithTask();
    app(ThreadParticipants::class)->record($thread, User::factory()->create());
    $this->travelTo(now()->startOfSecond());
    TaskRun::created(fn () => $this->travel(1)->second());

    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(), null);

    expect($thread->refresh()->shared_work_started_at->equalTo($run->started_at))->toBeTrue();
});
