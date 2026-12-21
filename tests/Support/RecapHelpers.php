<?php

use App\Enums\TaskRunKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRunLogData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ThreadTurnHelpers.php';
require_once __DIR__ . '/ThreadTurnsHelpers.php';
require_once __DIR__ . '/FinishTurnHelpers.php';

/**
 * A team thread Priya started through the product's own entry point and whose first turn has finished. Jonas has not
 * acted yet.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function recapWorld(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    app(ThreadTurns::class)->start($task, 'Rename the Won column', $priya, 'sonnet');
    finishRecapTurn($thread, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail(), 'Renamed it.');

    return [$thread->refresh(), $priya, $jonas];
}

/**
 * A person asks Claude something through the product's own entry point; the turn starts on an idle thread.
 */
function recapAsk(Thread $thread, User $person, string $text): TaskRun
{
    return app(ThreadTurns::class)->start($thread->headTask() ?? throw new LogicException('The thread has no task.'), $text, $person, 'sonnet', TaskRunKind::FollowUp, shownText: $text);
}

/**
 * The runner reads the prompt: the turn is running. Lines go through the driver the way the broker delivers them.
 */
function startRecapTurn(Thread $thread, TaskRun $run): TaskRun
{
    $thread->refresh();

    if ($thread->runner_generation < 1) {
        pushRunnerLine($thread, $thread->applied_sequence + 1, ['type' => 'runner', 'event' => 'started', 'pid' => 1, 'holdsSteps' => true]);
    }

    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'started']);

    return $run->refresh();
}

/**
 * @param  array<string, mixed>  $line
 */
function pushRecapLine(Thread $thread, array $line): void
{
    $thread->refresh();
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, $thread->runner_generation, $thread->applied_sequence + 1, $line));
}

/**
 * Ends a run the way the runner does: the prompt starts, a `result` line arrives through the driver and the turn ends
 * once the tracker's grace window has passed. A `Failed` end is a result line the account classifier reads as a
 * rejected credential.
 */
function finishRecapTurn(Thread $thread, TaskRun $run, string $result, TurnState $to = TurnState::Completed): TaskRun
{
    startRecapTurn($thread, $run);
    pushRecapLine($thread, $to === TurnState::Failed ? resultEvent($result, ['is_error' => true, 'api_error_status' => 401]) : resultEvent($result));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);

    if ($run->refresh()->turn_state === TurnState::Running) {
        test()->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
        app(ThreadDriver::class)->tick();
    }

    return $run->refresh();
}

/**
 * A person says they have looked at the thread, through the route the page posts.
 */
function recapSeen(Thread $thread, User $person): void
{
    test()->actingAs($person)->postJson(route('threads.seen', $thread))->assertNoContent();
}

/**
 * A person comments through the route the composer posts to.
 */
function recapComment(Thread $thread, User $person, string $body): void
{
    test()->actingAs($person)->postJson(route('threads.comments.store', $thread), ['body' => $body])->assertOk();
}

/**
 * What the thread page gives the builder: the runs summaries.
 *
 * @return list<array<string, mixed>>
 */
function recapRuns(Thread $thread): array
{
    return ThreadRunLogData::runs(recapFresh($thread));
}

/**
 * The thread as the next request would load it: no run boundaries kept from an earlier call.
 */
function recapFresh(Thread $thread): Thread
{
    $thread->unsetRelation('runBoundaries');

    return $thread->refresh();
}

/**
 * The statements one call runs.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return array{0: T, 1: int}
 */
function countingQueries(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = $callback();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$result, $queries];
}

/**
 * A person asks, and the turn runs to its end with the given result.
 */
function recapFinishedAsk(Thread $thread, User $person, string $result): TaskRun
{
    return finishRecapTurn($thread, recapAsk($thread->refresh(), $person, 'Change something'), $result);
}
