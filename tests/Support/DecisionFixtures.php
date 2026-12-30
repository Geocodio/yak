<?php

use App\Enums\DecisionState;
use App\Enums\QueuePauseReason;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Str;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/ThreadTurnsHelpers.php';

/*
 * A thread with work of several people, written row by row. No turn runs through the driver: a test pays for a turn
 * only when the code under test starts one, and then everything outside the database is a fake.
 */

/**
 * A team thread that Priya started and Jonas joined. Nothing has run yet. Sam has not acted.
 *
 * @param  array<string, mixed>  $attributes
 */
function decisionFixture(array $attributes = []): stdClass
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();

    [$thread, $task] = threadWithTask();
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Success->value]);
    $task->refresh();

    $world = new stdClass;
    $world->priya = User::factory()->create(['name' => 'Priya Nair']);
    $world->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $world->sam = User::factory()->create(['name' => 'Sam Example']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $world->priya->id, 'owner_user_id' => $world->priya->id, 'shared_work_started_at' => now()])->save();
    app(ThreadParticipants::class)->record($thread, $world->priya, now());
    app(ThreadParticipants::class)->record($thread, $world->jonas, now());
    $thread->refresh()->forceFill($attributes)->save();
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $world->thread = $thread->refresh();
    $world->task = $task;

    return $world;
}

/**
 * A turn of the thread with the prompt that asked for it. `$person` null is a sender without a Yak account, or nobody
 * when the message has no name either.
 *
 * @param  array<string, mixed>  $message  attributes of the prompt message
 */
function decisionTurn(stdClass $world, ?User $person, string $text, TurnState $state = TurnState::Completed, array $message = []): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $world->task->id, 'thread_id' => $world->thread->id, 'turn_state' => $state, 'model' => 'sonnet']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => $text, 'source' => 'thread', 'author_user_id' => $person?->id, 'author_name' => $person?->name, ...$message]);

    return $run;
}

/**
 * A request that waits behind the thread's turns.
 */
function decisionWaiting(stdClass $world, ?User $person, string $text, string $source = 'thread', ?string $name = null): PendingSteeringMessage
{
    $row = PendingSteeringMessage::queueFor($world->task, $text, $source, authorName: $name ?? $person?->name, authorUserId: $person?->id);
    $row->forceFill(['uuid' => (string) Str::uuid()])->save();

    return $row;
}

/**
 * Priya's request is done and Jonas's request waits.
 *
 * @return array{0: stdClass, 1: TaskRun, 2: PendingSteeringMessage}
 */
function decisionClash(): array
{
    $world = decisionFixture();
    $first = decisionTurn($world, $world->priya, 'Group the board by stage');

    return [$world, $first, decisionWaiting($world, $world->jonas, 'Group the board by owner')];
}

/**
 * Sam held Jonas's waiting request against Priya's finished one, through the service the route calls.
 *
 * @return array{0: stdClass, 1: ThreadDecision, 2: PendingSteeringMessage, 3: TaskRun}
 */
function decisionHeld(): array
{
    [$world, $first, $row] = decisionClash();
    $decision = app(ThreadDecisions::class)->raiseByHand($world->thread, $world->sam, $row->id, 'Both change how the board is grouped.');
    $world->thread->refresh();

    return [$world, $decision, $row, $first];
}

/**
 * A shared file a turn of the thread saved.
 */
function decisionFile(stdClass $world, ?TaskRun $run, string $name): Artifact
{
    return Artifact::factory()->shared($name)->create(['yak_task_id' => $world->task->id, 'task_run_id' => $run?->id]);
}

/**
 * The team chose Build both about `board.html`: the decision waits for a pick and holds the queue. The build turn is
 * over, and wrote the variants named.
 *
 * @param  list<string>  $written
 */
function decisionVariantsOf(stdClass $world, array $written = ['board.variant-a.html', 'board.variant-b.html']): ThreadDecision
{
    $board = decisionFile($world, null, 'board.html');
    $build = decisionTurn($world, $world->jonas, 'Group the board by owner');

    foreach ($written as $name) {
        decisionFile($world, $build, $name);
    }

    $world->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Decision, 'queue_paused_at' => now()])->save();

    return ThreadDecision::factory()->variants()->create([
        'thread_id' => $world->thread->id, 'artifact_id' => $board->id, 'state' => DecisionState::Variants,
        'first_user_id' => $world->priya->id, 'second_user_id' => $world->jonas->id, 'decided_by_user_id' => $world->sam->id,
    ]);
}

/**
 * The turns started after `$run`, oldest first.
 *
 * @return list<TaskRun>
 */
function decisionRunsAfter(stdClass $world, TaskRun|int $run): array
{
    return TaskRun::query()->where('thread_id', $world->thread->id)->where('id', '>', $run instanceof TaskRun ? $run->id : $run)->orderBy('id')->get()->all();
}

function decisionLastRunId(stdClass $world): int
{
    return (int) TaskRun::query()->where('thread_id', $world->thread->id)->max('id');
}

/**
 * Every push about a decision from here on, as `[names of the recipients, body, tag]`.
 */
function decisionPushes(): ArrayObject
{
    $pushes = new ArrayObject;
    test()->mock(ThreadPush::class)->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, iterable $recipients, string $body, ?string $tag = null) use ($pushes): int {
        if ($event === PushEvent::Decision) {
            $pushes[] = [collect($recipients)->pluck('name')->sort()->values()->all(), $body, $tag];
        }

        return 0;
    });

    return $pushes;
}

/**
 * The thread as the database has it.
 */
function decisionThreadOf(stdClass $world): Thread
{
    return Thread::query()->findOrFail($world->thread->id);
}

/**
 * Whether the open pages were told last to show the thread as it is now.
 */
function decisionPagesAreCurrent(stdClass $world): bool
{
    $shown = ThreadEvent::query()->where('thread_id', $world->thread->id)->where('type', 'thread')->orderByDesc('sequence')->get()
        ->first(fn (ThreadEvent $event): bool => isset($event->payload['showKey']));

    return $shown !== null && $shown->payload['showKey'] === ThreadShowChanged::key($world->thread->id);
}
