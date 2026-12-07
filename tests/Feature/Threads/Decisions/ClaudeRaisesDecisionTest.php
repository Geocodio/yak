<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\QueuePauseReason;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use App\Services\Threads\Decisions\DecisionsToolRouter;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../../Support/DecisionHelpers.php';

it('puts the drained request back once and pauses the queue', function () {
    [$thread, $priya, $jonas, , $run] = decisionWorldRunningJonas();

    $answer = raiseThroughClaude($thread);
    $rows = PendingSteeringMessage::queuedRequestsFor($thread->refresh())->get();
    $decision = ThreadDecision::query()->sole();

    expect($answer)->toBe(DecisionsToolRouter::RAISED_SENTENCE)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->author_user_id)->toBe($jonas->id)
        ->and($rows[0]->text)->toBe('Group the board by owner')
        ->and($rows[0]->starts_as)->toBeNull()
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and($decision->raised_by_user_id)->toBeNull()
        ->and($decision->task_run_id)->toBe($run->id)
        ->and($decision->first_user_id)->toBe($priya->id)
        ->and($decision->first_is_done)->toBeTrue()
        ->and($decision->pending_steering_message_id)->toBe($rows[0]->id);
});

it('ends the raising turn and starts nothing', function () {
    [$thread, , , , $run] = decisionWorldRunningJonas();
    raiseThroughClaude($thread);

    finishRecapTurn($thread, $run, 'Raised a decision.');
    app(QueuedMessageRunner::class)->afterTurn($run->refresh());

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread->refresh())->count())->toBe(1)
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('keeps the held request and the pause when the raising turn is stopped', function () {
    [$thread, $priya, , , $run] = decisionWorldRunningJonas();
    raiseThroughClaude($thread);

    test()->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    expect(PendingSteeringMessage::queuedRequestsFor($thread->refresh())->count())->toBe(1)
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(ThreadDecision::query()->sole()->state->value)->toBe('open');
});

it('keeps the held request and the pause when the raising turn fails', function () {
    [$thread, , , , $run] = decisionWorldRunningJonas();
    raiseThroughClaude($thread);

    finishRecapTurn($thread, $run, 'Credential rejected.', TurnState::Failed);

    expect(PendingSteeringMessage::queuedRequestsFor($thread->refresh())->count())->toBe(1)
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(ThreadDecision::query()->sole()->state->value)->toBe('open');
});

it('refuses a second raise in the same turn', function () {
    [$thread] = decisionWorldRunningJonas();
    raiseThroughClaude($thread);

    $answer = raiseThroughClaude($thread->refresh());

    expect($answer)->toBe(DecisionsToolRouter::ALREADY_OPEN_SENTENCE)
        ->and(ThreadDecision::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread->refresh())->count())->toBe(1);
});

it('starts the request once when someone answers', function () {
    [$thread, , $jonas, $sam, $run] = decisionWorldRunningJonas();
    raiseThroughClaude($thread);
    finishRecapTurn($thread, $run, 'Raised a decision.');

    chooseDecision($thread->refresh(), $sam, ThreadDecision::query()->sole(), 'second')->assertOk();
    app(QueuedMessageRunner::class)->afterTurn($run->refresh());

    $started = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->get();

    expect($started)->toHaveCount(1)
        ->and(TurnRequester::userIdOf($started[0]))->toBe($jonas->id)
        ->and($started[0]->prompt)->toContain('[Yak: decision by Sam Example]')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread->refresh())->count())->toBe(0);
});

it("does not count a person's own earlier request as a clash", function () {
    [$thread, , , , $run] = decisionWorldRunningJonas();
    TaskRun::query()->where('thread_id', $thread->id)->where('id', '<', $run->id)->update(['turn_state' => TurnState::Failed->value]);

    expect(raiseThroughClaude($thread->refresh()))->toBe(DecisionsToolRouter::NO_COUNTERPART_SENTENCE)
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0);
});

it('refuses alone and runs no decisions query', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer', 'interrupt')->byDefault();
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    app(ThreadMessageSender::class)->send($thread->refresh(), $priya, new ThreadMessageInput('Rename the Won column', null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    startRecapTurn($thread, decisionRunningTurn($thread));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $answer = raiseThroughClaude($thread->refresh());
    $statements = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($answer)->toBe(DecisionsToolRouter::ALONE_SENTENCE)
        ->and(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_decisions'))))->toBe([])
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0);
});

it('cannot hold a note set turn', function () {
    [$thread, , , , $run] = decisionWorldRunningJonas();
    DB::table('thread_turn_messages')->where('task_run_id', $run->id)->update(['note_set' => json_encode(['notes' => []])]);

    expect(raiseThroughClaude($thread->refresh()))->toBe(DecisionsToolRouter::NOTE_SET_SENTENCE)
        ->and(ThreadDecision::query()->count())->toBe(0);
});

it('refuses input without a reason', function () {
    [$thread] = decisionWorldRunningJonas();

    expect(raiseThroughClaude($thread, ['first_request' => 'a', 'second_request' => 'b']))->toBe(DecisionsToolRouter::BAD_INPUT_SENTENCE)
        ->and(ThreadDecision::query()->count())->toBe(0);
});

/**
 * Priya asked to sort each stage (then Sam asked `$samSays`, when given) and Elena asked for the contract end dates, both done; Jonas's request runs now.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: User, 5: TaskRun}
 */
function threePeopleWorld(?string $samSays = null): array
{
    [$thread, $priya, $jonas] = recapWorld();
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    $ask = function (User $person, string $text) use ($thread): void {
        YakTask::query()->whereKey($thread->refresh()->headTask()?->id)->update(['status' => TaskStatus::Success->value]);
        app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    };
    $ask($priya, "Sort each stage by next step\nOldest first.");
    finishRecapTurn($thread, decisionRunningTurn($thread), 'Sorted it.');
    if ($samSays !== null) {
        $ask($sam, $samSays);
        finishRecapTurn($thread, decisionRunningTurn($thread), 'Done.');
    }
    $ask($elena, 'Show the contract end date on each card');
    finishRecapTurn($thread, decisionRunningTurn($thread), 'Added the dates.');
    $ask($jonas, 'Group the board by owner');
    $run = startRecapTurn($thread, decisionRunningTurn($thread));

    return [$thread->refresh(), $priya, $jonas, $elena, $sam, $run];
}

it('names the person whose request Claude says is undone when three people asked', function () {
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    $push = FakePushEndpoint::install();
    [$thread, $priya, $jonas, $elena, $sam, $run] = threePeopleWorld();
    foreach ([$priya, $jonas, $elena, $sam] as $person) {
        $push->subscription($person);
    }
    Notification::fake();

    $answer = raiseThroughClaude($thread->refresh(), ['first_request' => 'Sort each stage by next step', 'second_request' => 'Group the board by owner', 'reason' => 'Grouping by owner undoes the sort Priya asked for.']);
    $decision = ThreadDecision::query()->sole();
    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->latest('sequence')->firstOrFail();

    expect($answer)->toBe(DecisionsToolRouter::RAISED_SENTENCE)
        ->and($decision->first_user_id)->toBe($priya->id)
        ->and($decision->first_text)->toStartWith('Sort each stage by next step')
        ->and($event->payload['first']['person']['firstName'])->toBe('Priya')
        ->and(Notification::sent($priya, ThreadPushNotification::class))->toHaveCount(1)
        ->and(Notification::sent($jonas, ThreadPushNotification::class))->toHaveCount(1)
        ->and(Notification::sent($elena, ThreadPushNotification::class))->toHaveCount(0);

    finishRecapTurn($thread, $run, 'Raised a decision.');
    chooseDecision($thread->refresh(), $sam, $decision, 'second')->assertOk();
    $started = runsAfter($thread, $run);

    expect($started)->toHaveCount(1)
        ->and($started[0]->prompt)->toContain("even where it undoes Priya Nair's earlier request: “Sort each stage by next step")
        ->and($started[0]->prompt)->not->toContain('Elena');
});

it('weighs the newest request of another person when Claude names none that was asked', function () {
    [$thread, , , $elena] = threePeopleWorld();

    raiseThroughClaude($thread, ['first_request' => 'Colour the cards by region', 'second_request' => 'Group the board by owner', 'reason' => 'Both change the board.']);

    expect(ThreadDecision::query()->sole()->first_user_id)->toBe($elena->id);
});

it("does not let a third person's one-letter request capture Claude's words", function () {
    [$thread, $priya, , $elena, , $run] = threePeopleWorld('a');

    raiseThroughClaude($thread->refresh(), ['first_request' => 'Sort each stage by next step', 'second_request' => 'Group the board by owner', 'reason' => 'Grouping by owner undoes the sort Priya asked for.']);
    $decision = ThreadDecision::query()->sole();
    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->latest('sequence')->firstOrFail();

    expect($decision->first_user_id)->toBe($priya->id)
        ->and($decision->first_text)->toStartWith('Sort each stage by next step')
        ->and($event->payload['first']['person']['firstName'])->toBe('Priya');

    finishRecapTurn($thread, $run, 'Raised a decision.');
    chooseDecision($thread->refresh(), $elena, $decision, 'second')->assertOk();
    $started = runsAfter($thread, $run);

    expect($started)->toHaveCount(1)
        ->and($started[0]->prompt)->toContain("even where it undoes Priya Nair's earlier request: “Sort each stage by next step")
        ->and($started[0]->prompt)->not->toContain('Sam Example');
});

it('prefers the request equal to Claude\'s words over a newer shorter one they contain', function () {
    [$thread, $priya] = threePeopleWorld('Sort each stage');

    raiseThroughClaude($thread->refresh(), ['first_request' => 'Sort each stage by next step', 'second_request' => 'Group the board by owner', 'reason' => 'Both change the order.']);

    expect(ThreadDecision::query()->sole()->first_user_id)->toBe($priya->id);
});
