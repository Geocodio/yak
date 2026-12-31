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

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('gives each person one position and marks the thread shared when the second person acts', function (): void {
    $thread = Thread::factory()->create();
    $participants = app(ThreadParticipants::class);
    [$first, $second, $third] = User::factory()->count(3)->create()->all();

    $participants->record($thread, null);
    expect(ThreadParticipant::query()->count())->toBe(0)
        ->and($participants->positionOf($thread, null))->toBeNull();

    $participants->record($thread, $first, now()->subHours(3));
    expect($thread->fresh()->shared_work_started_at)->toBeNull()
        ->and($participants->positionOf($thread, $first))->toBe(1);

    $participants->record($thread, $second, $sharedAt = now()->subHours(2));

    expect($thread->isDirty('shared_work_started_at'))->toBeFalse()
        ->and($thread->hasSharedWork())->toBeTrue();

    $participants->record($thread, $first, now()->subHour());
    $participants->record($thread, $third, $sharedAt);
    DB::transaction(fn () => $participants->record($thread, $first));

    expect($thread->refresh()->shared_work_started_at->equalTo($sharedAt))->toBeTrue()
        ->and($participants->positionOf($thread, $first))->toBe(1)
        ->and($participants->positionOf($thread, $second))->toBe(2)
        ->and($participants->positionOf($thread, $third))->toBe(3)
        ->and(ThreadParticipant::query()->where('thread_id', $thread->id)->count())->toBe(3)
        ->and(fn () => ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'position' => 1]))->toThrow(QueryException::class);
});

it('backfills participants from earlier runs and marks only shared threads', function (): void {
    [$thread, $solo, $unattributed] = Thread::factory()->count(3)->create()->all();
    [$priya, $jonas] = User::factory()->count(2)->create()->all();
    $run = fn (Thread $thread, ?User $driver, int $daysAgo) => TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $driver?->id, 'started_at' => now()->subDays($daysAgo)]);
    $run($thread, $jonas, 2);
    $run($thread, $priya, 1);
    $run($thread, $jonas, 0);
    $run($solo, $priya, 0);
    $run($unattributed, $priya, 0);
    $run($unattributed, null, 0);

    (new BackfillThreadParticipants)->run();

    $participants = app(ThreadParticipants::class);
    $jonasRow = ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $jonas->id)->sole();

    expect($jonasRow->first_acted_at->equalTo(now()->subDays(2)))->toBeTrue()
        ->and($participants->positionOf($thread, $jonas))->toBe(1)
        ->and($participants->positionOf($thread, $priya))->toBe(2)
        ->and($participants->positionOf($solo, $priya))->toBe(1)
        ->and(ThreadParticipant::query()->where('thread_id', $unattributed->id)->count())->toBe(1)
        ->and($thread->refresh()->shared_work_started_at)->not->toBeNull()
        ->and($solo->refresh()->shared_work_started_at)->toBeNull()
        ->and($unattributed->refresh()->shared_work_started_at)->toBeNull();
});

it('marks the run in which the second person arrives with the start of that run', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->byDefault();
    [$thread, $task] = threadWithTask();
    app(ThreadParticipants::class)->record($thread, User::factory()->create());
    TaskRun::created(fn () => $this->travel(1)->second());

    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(), null);

    expect($thread->refresh()->shared_work_started_at->equalTo($run->started_at))->toBeTrue();
});
