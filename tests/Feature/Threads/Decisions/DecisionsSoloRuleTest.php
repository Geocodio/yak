<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskStatus;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/DecisionHelpers.php';

/**
 * The statements one call runs, as text.
 *
 * @return list<string>
 */
function decisionStatementsOf(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $statements = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $statements;
}

/**
 * @param  list<string>  $statements
 */
function expectNoDecisionsQuery(array $statements): void
{
    expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_decisions'))))->toBe([]);
}

/**
 * Priya alone: her turn runs and a second request of hers waits behind it, queued with the composer's own call.
 *
 * @return array{0: Thread, 1: User, 2: PendingSteeringMessage}
 */
function soloWorldWithWaitingRequest(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$thread, $task] = threadWithTask();
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Success->value]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    app(ThreadTurns::class)->start($task, 'Group the board by stage', $priya, 'sonnet');
    app(ThreadMessageSender::class)->send($thread->refresh(), $priya, new ThreadMessageInput('Also sort each stage by value', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));

    return [$thread->refresh(), $priya, PendingSteeringMessage::query()->latest('id')->firstOrFail()];
}

it('lets one person alone raise nothing and runs no decisions query', function () {
    [$thread, $priya, $request] = soloWorldWithWaitingRequest();
    $status = null;

    $statements = decisionStatementsOf(function () use ($thread, $priya, $request, &$status): void {
        $status = raiseByHand($thread, $priya, $request)->getStatusCode();
    });

    expectNoDecisionsQuery($statements);
    expect($status)->toBe(409)
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->where('type', 'decision')->count())->toBe(0);
});

it('builds the queue and changes the queued rows alone with no decisions query', function () {
    [$thread, $priya, $request] = soloWorldWithWaitingRequest();

    expectNoDecisionsQuery(decisionStatementsOf(function () use ($thread, $priya): void {
        $queued = ThreadQueuedMessagesData::for($thread, $priya);
        ThreadQueueData::for($thread, $priya, $queued);
    }));

    expectNoDecisionsQuery(decisionStatementsOf(fn () => app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $request->id, $priya)));
});

it('renders the thread page of one person with no decisions query', function () {
    [$thread, $priya] = soloWorldWithWaitingRequest();

    expectNoDecisionsQuery(decisionStatementsOf(fn () => $this->actingAs($priya)->get(route('threads.show', $thread))->assertOk()));
});
