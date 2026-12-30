<?php

use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Services\Threads\QueuedMessages;
use Illuminate\Support\Facades\DB;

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
 * @param  array<int, string>  $statements
 */
function expectNoDecisionsQuery(array $statements): void
{
    expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_decisions'))))->toBe([]);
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

    $statements = decisionStatementsOf(fn () => $this->actingAs($priya)->get(route('threads.show', $thread))->assertOk());

    // The sidebar finds the error threads of the whole team, and one that waits for a pick is among them. That reads threads, not the decisions of this one.
    expectNoDecisionsQuery(array_filter($statements, fn (string $sql): bool => preg_match('/^select .threads.\.\*.*merge_keeps_open/s', $sql) !== 1));
});
