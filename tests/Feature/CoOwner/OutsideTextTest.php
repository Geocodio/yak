<?php

use App\Enums\TaskStatus;
use App\Models\AutomationRun;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\OutsideText;
use Illuminate\Support\Str;

/** A thread that an automation started with a text from outside, a minute ago. */
function threadFromOutside(): Thread
{
    $thread = Thread::factory()->create(['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    test()->travel(1)->minutes();

    return $thread;
}

function personWritesIn(Thread $thread): YakTask
{
    $person = User::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'thread', 'author_user_id' => $person->id, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'source' => 'thread']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'thread', 'author_user_id' => $person->id]);

    return $task;
}

it('carries the outside text into a thread that Claude started from such a thread, until a person writes', function (): void {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'thread', 'context' => json_encode([YakTask::STARTED_FROM_THREAD => 7, YakTask::STARTED_FROM_OUTSIDE_TEXT => true])]);
    $this->travel(1)->minutes();

    expect(app(OutsideText::class)->directs($thread))->toBeTrue();

    personWritesIn($thread);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

it('does not hold a thread that Claude started from work a person asked for', function (): void {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'thread', 'context' => json_encode([YakTask::STARTED_FROM_THREAD => 7, YakTask::STARTED_FROM_OUTSIDE_TEXT => false])]);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

it('lets a person take the work up from the main thread or from the thread it continues', function (Closure $next): void {
    $first = threadFromOutside();
    $thread = $next($first);

    expect(app(OutsideText::class)->directs($thread))->toBeTrue();

    personWritesIn($first);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
})->with([
    'the main thread' => [fn (Thread $first): Thread => Thread::factory()->child($first)->create()],
    'the thread it continues' => [fn (Thread $first): Thread => Thread::factory()->create(['continued_from_thread_id' => $first->id])],
]);

it('holds the work while an alert has yet to start, also after a person wrote', function (): void {
    $thread = Thread::factory()->create();
    $alert = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'sentry', 'status' => TaskStatus::Pending]);
    $this->travel(1)->minutes();
    personWritesIn($thread);

    expect(app(OutsideText::class)->directs($thread))->toBeTrue();

    $alert->update(['status' => TaskStatus::Running]);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

it('does not hold the work for a note of Yak itself that still waits', function (): void {
    $thread = threadFromOutside();
    $task = personWritesIn($thread);
    PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'queue', 'root_task_id' => $task->id, 'source' => 'system', 'text' => 'The runner restarted.']);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});
