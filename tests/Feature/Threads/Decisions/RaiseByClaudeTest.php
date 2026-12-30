<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\QueuePauseReason;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadDecision;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Decisions\DecisionsToolRouter;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/DecisionFixtures.php';

/**
 * Priya's request is done and Jonas's runs: the turn Claude can raise a decision on.
 *
 * @return array{0: stdClass, 1: TaskRun, 2: TaskRun}
 */
function decisionClaudeWorld(): array
{
    $world = decisionFixture();
    $first = decisionTurn($world, $world->priya, "Sort each stage by next step\nOldest first.");
    $running = decisionTurn($world, $world->jonas, 'Group the board by owner', TurnState::Running);

    return [$world, $first, $running];
}

/**
 * @param  array<string, mixed>  $input
 */
function decisionRaiseTool(stdClass $world, array $input = []): YakToolResult
{
    $input = ['first_request' => 'Sort each stage by next step', 'second_request' => 'Group the board by owner', 'reason' => 'Both change the board.', ...$input];

    return app(YakToolRouter::class)->handle(decisionThreadOf($world), new YakToolCall(Str::uuid()->toString(), 'raise_decision', $input));
}

it('puts the running request back as one waiting message that the decision holds', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $pushes = decisionPushes();
    [$world, $first, $running] = decisionClaudeWorld();
    $behind = decisionWaiting($world, $world->priya, 'Add a footer');

    $result = decisionRaiseTool($world, ['reason' => "Grouping undoes\nthe sort."]);

    $decision = ThreadDecision::query()->sole();
    $rows = PendingSteeringMessage::queuedRequestsFor(decisionThreadOf($world))->get();

    expect([$result->isError, $result->content])->toBe([false, DecisionsToolRouter::RAISED_SENTENCE])
        ->and($rows->pluck('text')->all())->toBe(['Group the board by owner', 'Add a footer'])
        ->and($rows[0]->author_user_id)->toBe($world->jonas->id)
        ->and($rows[0]->author_name)->toBe('Jonas Lund')
        ->and($rows[0]->model)->toBe('sonnet')
        ->and($rows[0]->starts_as)->toBeNull()
        ->and($rows[1]->id)->toBe($behind->id)
        ->and($decision->pending_steering_message_id)->toBe($rows[0]->id)
        ->and($decision->raised_by_user_id)->toBeNull()
        ->and($decision->task_run_id)->toBe($running->id)
        ->and($decision->first_task_run_id)->toBe($first->id)
        ->and($decision->first_user_id)->toBe($world->priya->id)
        ->and($decision->first_is_done)->toBeTrue()
        ->and($decision->reason)->toBe('Grouping undoes the sort.')
        ->and(decisionPagesAreCurrent($world))->toBeTrue()
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and($pushes->getArrayCopy())->toBe([[['Jonas Lund', 'Priya Nair'], "Yak raised a decision: Jonas's request would undo Priya's", "decision-{$decision->id}"]]);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type === 'decision');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type !== 'decision');

    expect(decisionRaiseTool($world)->content)->toBe(DecisionsToolRouter::ALREADY_OPEN_SENTENCE)
        ->and(ThreadDecision::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::queuedRequestsFor(decisionThreadOf($world))->count())->toBe(2);
});

it('starts nothing when the raising turn ends, however it ends', function (TurnState $end) {
    [$world, , $running] = decisionClaudeWorld();
    decisionRaiseTool($world);

    $running->forceFill(['turn_state' => $end])->save();
    app(QueuedMessageRunner::class)->afterTurn($running);

    expect(decisionRunsAfter($world, $running))->toBe([])
        ->and(PendingSteeringMessage::queuedRequestsFor(decisionThreadOf($world))->count())->toBe(1);
})->with([TurnState::Completed, TurnState::Failed]);

it('refuses input that is not three texts with a reason', function (array $input) {
    [$world] = decisionClaudeWorld();

    $result = decisionRaiseTool($world, $input);

    expect([$result->isError, $result->content])->toBe([true, DecisionsToolRouter::BAD_INPUT_SENTENCE])
        ->and(ThreadDecision::query()->count())->toBe(0);
})->with([
    'no first request' => [['first_request' => null]],
    'no second request' => [['second_request' => null]],
    'no reason' => [['reason' => null]],
    'a number as reason' => [['reason' => 5]],
    'a blank reason' => [['reason' => "  \n "]],
]);

it('tells Claude why it cannot raise', function (Closure $change, string $sentence) {
    [$world, $first, $running] = decisionClaudeWorld();
    $change($world, $first, $running);

    $result = decisionRaiseTool($world);

    expect([$result->isError, $result->content])->toBe([true, $sentence])
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(PendingSteeringMessage::queuedRequestsFor(decisionThreadOf($world))->count())->toBe(0)
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBeNull();
})->with([
    'one person works in the thread' => [fn ($world) => $world->thread->forceFill(['shared_work_started_at' => null])->save(), DecisionsToolRouter::ALONE_SENTENCE],
    'no turn runs' => [fn ($world, $first, $running) => $running->forceFill(['turn_state' => TurnState::Completed])->save(), DecisionsToolRouter::NO_TURN_SENTENCE],
    'nobody asked for the turn' => [fn ($world, $first, $running) => ThreadTurnMessage::query()->where('task_run_id', $running->id)->update(['author_user_id' => null, 'author_name' => null, 'source' => null]), DecisionsToolRouter::NOT_A_REQUEST_SENTENCE],
    'the turn reads the text of an automation' => [fn ($world, $first, $running) => ThreadTurnMessage::query()->where('task_run_id', $running->id)->update(['source' => PendingSteeringMessage::AUTOMATION_SOURCE]), DecisionsToolRouter::NOT_A_REQUEST_SENTENCE],
    'the turn handles notes' => [fn ($world, $first, $running) => ThreadTurnMessage::query()->where('task_run_id', $running->id)->update(['note_set' => json_encode(['notes' => []])]), DecisionsToolRouter::NOTE_SET_SENTENCE],
    'no other person has a completed request' => [fn ($world, $first) => $first->forceFill(['turn_state' => TurnState::Failed])->save(), DecisionsToolRouter::NO_COUNTERPART_SENTENCE],
]);

it('hands every other tool to the router behind it', function () {
    $world = decisionFixture();
    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldReceive('handle')->once()->andReturn(new YakToolResult(false, 'from the inner router'));

    $result = (new DecisionsToolRouter($inner, app(ThreadDecisions::class)))->handle($world->thread, new YakToolCall(Str::uuid()->toString(), 'send_message', []));

    expect($result->content)->toBe('from the inner router');
});

/**
 * The text of the run the decision would weigh Jonas's request against, for turns written oldest first as
 * `[person, text, state]`.
 *
 * @param  list<array{0: ?string, 1: string, 2?: TurnState, 3?: array<string, mixed>}>  $turns
 */
function decisionCounterpartOf(array $turns, string $claudeSays = ''): ?string
{
    $world = decisionFixture();
    $people = ['priya' => $world->priya, 'jonas' => $world->jonas, 'elena' => User::factory()->create(['name' => 'Elena Costa']), 'namesake' => User::factory()->create(['name' => 'Jonas Lund'])];
    $ids = [];

    foreach ($turns as $turn) {
        $run = decisionTurn($world, $turn[0] === null ? null : $people[$turn[0]], $turn[1], $turn[2] ?? TurnState::Completed, $turn[3] ?? []);
        $ids[$run->id] = $turn[1];
    }

    $found = app(ThreadDecisions::class)->counterpartFor($world->thread, $world->jonas->id, 'Jonas Lund', null, $claudeSays);

    return $found === null ? null : $ids[$found['run']->id];
}

it('weighs the completed request of another person that matches what Claude says', function (array $turns, string $claudeSays, ?string $expected) {
    expect(decisionCounterpartOf($turns, $claudeSays))->toBe($expected);
})->with([
    'the newest when Claude says nothing' => [[['priya', 'Older'], ['elena', 'Newer']], '', 'Newer'],
    'never their own' => [[['priya', 'Hers'], ['jonas', 'His']], 'His', 'Hers'],
    'only completed turns' => [[['priya', 'Done'], ['elena', 'Failed', TurnState::Failed]], '', 'Done'],
    'an equal first line, whatever its case and spaces' => [[['priya', "Sort  Each Stage\nmore"], ['elena', 'Show the end date']], ' sort each stage ', "Sort  Each Stage\nmore"],
    'an equal line before a newer line that contains it' => [[['priya', 'Sort each stage'], ['elena', 'Sort each stage by next step']], 'Sort each stage', 'Sort each stage'],
    'a line that contains the words, of 12 characters' => [[['priya', 'abcdefghijkl and more'], ['elena', 'other work']], 'abcdefghijkl', 'abcdefghijkl and more'],
    'not one of 11 characters' => [[['priya', 'abcdefghijk and more'], ['elena', 'other work']], 'abcdefghijk', 'other work'],
    'the longest contained line' => [[['priya', 'Sort each stage by next'], ['elena', 'Sort each stage']], 'Please Sort each stage by next step', 'Sort each stage by next'],
    'the newest of two that match equally' => [[['priya', 'Sort each stage by value'], ['elena', 'Sort each stage by date']], 'Sort each stage', 'Sort each stage by date'],
    'a sender without an account, by name' => [[[null, 'From Slack', TurnState::Completed, ['author_name' => 'Elena', 'source' => 'slack']], ['jonas', 'His']], '', 'From Slack'],
    'not a sender without an account under the same name' => [[[null, 'From Slack', TurnState::Completed, ['author_name' => 'Jonas Lund', 'source' => 'slack']]], '', null],
    'another person with the same name' => [[['priya', 'Hers'], ['namesake', 'Theirs']], '', 'Theirs'],
    'never their own, also under a name they had before' => [[['priya', 'Hers'], ['jonas', 'His', TurnState::Completed, ['author_name' => 'J. Lund']]], '', 'Hers'],
    'a short line that is equal apart from the spaces around it' => [[['priya', 'Ok then'], ['elena', 'other work']], '  ok then  ', 'Ok then'],
    'an older turn without any text does not count as a match' => [[['priya', 'Start'], ['priya', ''], ['elena', 'Newer']], '', 'Newer'],
    'not a turn nobody asked for' => [[[null, 'Sentry', TurnState::Completed, ['author_name' => null, 'source' => null]]], '', null],
]);

it('reads the request of a first run from its task, and never another person\'s text for a later run', function () {
    $world = decisionFixture();
    $world->task->forceFill(['description' => 'Rename the Won column'])->save();
    $first = decisionTurn($world, $world->priya, '');
    $running = decisionTurn($world, $world->jonas, 'Group the board', TurnState::Running);

    expect(app(ThreadDecisions::class)->raiseFromClaude($world->thread, $running, 'They clash.')->first_text)->toBe('Rename the Won column');

    ThreadDecision::query()->delete();
    PendingSteeringMessage::query()->delete();
    $first->delete();
    decisionThreadOf($world)->forceFill(['queue_paused_reason' => null])->save();
    decisionTurn($world, $world->jonas, 'Earlier', TurnState::Failed);
    decisionTurn($world, $world->priya, '');
    $again = decisionTurn($world, $world->jonas, 'Group the board', TurnState::Running);

    expect(app(ThreadDecisions::class)->raiseFromClaude(decisionThreadOf($world), $again, 'They clash.')->first_text)->toBe('');
});

it('never weighs a turn that reads the report of another thread, also when it runs in a person\'s name', function () {
    $world = decisionFixture();
    $hers = decisionTurn($world, $world->priya, 'Hers');
    $report = decisionTurn($world, User::factory()->create(), '');
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $report->id, 'text' => 'The sub-thread finished.', 'source' => PendingSteeringMessage::STACK_SOURCE]);

    expect(app(ThreadDecisions::class)->counterpartFor($world->thread, $world->jonas->id, 'Jonas Lund', null)['run']->id)->toBe($hers->id);
});

it('looks for a match among the 20 newest completed turns only', function () {
    $world = decisionFixture();
    $found = fn (): ?int => app(ThreadDecisions::class)->counterpartFor($world->thread, $world->jonas->id, 'Jonas Lund', null, 'The oldest request of all')['run']->id ?? null;
    $oldest = decisionTurn($world, $world->priya, 'The oldest request of all');

    foreach (range(1, 19) as $number) {
        $newest = decisionTurn($world, $world->priya, "Request {$number}");
    }

    expect($found())->toBe($oldest->id);

    $newest = decisionTurn($world, $world->priya, 'Request 20');

    expect($found())->toBe($newest->id);
});

it('weighs the request the tool names, also when a newer one stands after it', function () {
    $world = decisionFixture();
    $named = decisionTurn($world, $world->priya, 'Sort each stage by next step');
    decisionTurn($world, User::factory()->create(), 'Show the end date');
    decisionTurn($world, $world->jonas, 'Group the board by owner', TurnState::Running);

    decisionRaiseTool($world);

    expect(ThreadDecision::query()->sole()->first_task_run_id)->toBe($named->id);
});
