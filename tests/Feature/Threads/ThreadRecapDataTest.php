<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\MessageDelivery;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRecapData;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/RecapHelpers.php';
require_once __DIR__ . '/Notes/NoteTestHelpers.php';
require_once __DIR__ . '/../../Support/AgentFixtureHelpers.php';
require_once __DIR__ . '/../../Support/DecisionHelpers.php';

function recapFor(Thread $thread, User $viewer): ?array
{
    return ThreadRecapData::for(recapFresh($thread), $viewer, recapRuns($thread));
}

it('builds nothing and reads nothing for a thread with one person', function () {
    [$thread, $priya] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $priya, 'Another change.');

    recapFresh($thread);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, []));

    expect($recap)->toBeNull()
        ->and($queries)->toBe(0);
});

it('builds nothing for a legacy thread', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'A remark');
    $thread->forceFill(['is_legacy' => true])->save();

    recapFresh($thread);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, []));

    expect($recap)->toBeNull()
        ->and($queries)->toBe(0);
});

it('builds nothing after one query when nothing happened since the person left', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapFinishedAsk($thread, $jonas, 'Done for Jonas.');
    recapSeen($thread, $priya);
    $runs = recapRuns($thread);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, $runs));

    expect($recap)->toBeNull()
        ->and($queries)->toBe(1);
});

it("lists a request Jonas made after Priya left with Claude's closing line", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $jonas, "I renamed the column.\n\nThe Won column is now Closed.");

    $recap = recapFor($thread, $priya);
    $view = ThreadView::query()->where('user_id', $priya->id)->sole();

    expect($recap['items'])->toHaveCount(1)
        ->and($recap['items'][0]['kind'])->toBe('request')
        ->and($recap['items'][0]['person']['id'])->toBe($jonas->id)
        ->and($recap['items'][0]['text'])->toBe('asked for “Change something”. Claude: “The Won column is now Closed.”')
        ->and($recap['since'])->toBe($view->last_seen_at->toIso8601String())
        ->and($recap['afterSequence'])->toBe($view->last_read_sequence)
        ->and($recap['hasEarlier'])->toBeFalse();
});

it('says what was asked: the first line, cut at 80 characters, never the Yak line', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    $long = 'Sort the cards by next step and show the owner on every card so that nobody has to open one to see who has it';
    finishRecapTurn($thread, recapAsk($thread, $jonas, "[Yak: request from Jonas Lund]\n{$long}\nA second line."), 'Sorted.');

    $text = recapFor($thread, $priya)['items'][0]['text'];

    expect($text)->toBe('asked for “' . mb_substr($long, 0, 79) . '…”. Claude: “Sorted.”')
        ->and($text)->not->toContain('[Yak:')
        ->and($text)->not->toContain('second line');
});

it('names who stopped it', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Keep the Lost column'));
    app(ThreadTurns::class)->stop($thread->refresh(), $priya);
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $forElena = collect(recapFor($thread, $elena)['items'])->firstWhere('person.id', $jonas->id);
    $forPriya = recapFor($thread, $priya)['items'][0];

    expect($forElena['text'])->toBe('asked for “Keep the Lost column”. Stopped by Priya.')
        ->and($forPriya['person']['id'])->toBe($jonas->id)
        ->and($forPriya['text'])->toBe('asked for “Keep the Lost column”. Stopped by you.');
});

it('says a failed turn failed and a running one is running', function (?TurnState $end, string $text) {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    $run = recapAsk($thread, $jonas, 'Keep the Lost column');

    if ($end === null) {
        startRecapTurn($thread, $run);
    } else {
        finishRecapTurn($thread, $run, 'Nothing came of it.', $end);
    }

    $items = recapFor($thread, $priya)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['text'])->toBe($text);
})->with([
    'failed' => [TurnState::Failed, 'asked for “Keep the Lost column”. The turn failed.'],
    'running' => [null, 'asked for “Keep the Lost column”. Claude is working on it.'],
]);

it("lists the viewer's own request that finished while they were away", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $priya, 'The footer is fixed.');

    $items = recapFor($thread, $priya)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['person']['id'])->toBe($priya->id)
        ->and($items[0]['text'])->toBe('asked for “Change something”. Claude: “The footer is fixed.”');
});

it("leaves out the viewer's own comments and shows nothing when only they commented", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapComment($thread, $priya, 'First thought');
    recapComment($thread, $priya, 'Second thought');

    expect(recapFor($thread, $priya))->toBeNull();
});

it("lists others' comments with a plain excerpt", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, "**Keep** the Lost column\nsecond line");

    $items = recapFor($thread, $priya)['items'];
    $author = ThreadEvent::query()->where('type', 'comment')->sole()->payload['author'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['kind'])->toBe('comment')
        ->and($items[0]['text'])->toBe('commented: “Keep the Lost column”')
        ->and($items[0]['person'])->toEqual($author);
});

it('keeps the newest eight in order and says more happened', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);

    foreach (range(1, 6) as $number) {
        recapFinishedAsk($thread, $jonas, "Result {$number}.");

        if ($number <= 5) {
            recapComment($thread, $jonas, "Comment {$number}");
        }
    }

    $recap = recapFor($thread, $priya);
    $times = array_map(fn (array $item): int => strtotime($item['at']), $recap['items']);

    expect($recap['items'])->toHaveCount(8)
        ->and($times)->toBe(collect($times)->sort()->values()->all())
        ->and(end($recap['items'])['text'])->toBe('asked for “Change something”. Claude: “Result 6.”')
        ->and($recap['hasEarlier'])->toBeTrue();
});

it('lists a finished request before the comments made after it', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $jonas, 'The Won column is now Closed.');
    $this->travel(1)->hours();
    recapComment($thread, $jonas, 'First comment an hour later');
    $this->travel(1)->hours();
    recapComment($thread, $jonas, 'Second comment two hours later');

    $items = recapFor($thread, $priya)['items'];
    $times = array_map(fn (array $item): int => strtotime($item['at']), $items);

    expect(array_column($items, 'kind'))->toBe(['request', 'comment', 'comment'])
        ->and($times)->toBe(collect($times)->sort()->values()->all());
});

it('catches up a person who never opened the thread', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $recap = recapFor($thread, $elena);

    expect($recap['since'])->toBeNull()
        ->and($recap['afterSequence'])->toBeNull()
        ->and($recap['items'])->not->toBeEmpty();
});

it('places an old seen row by its time', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Before she looked');
    $this->travel(5)->seconds();
    recapSeen($thread, $priya);
    $this->travel(5)->seconds();
    recapComment($thread, $jonas, 'After she looked');
    ThreadView::query()->where('user_id', $priya->id)->update(['last_read_sequence' => null]);
    $runs = recapRuns($thread);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, $runs));

    expect(array_column($recap['items'], 'text'))->toBe(['commented: “After she looked”'])
        ->and($queries)->toBe(6);
});

it("does not list the viewer's earlier request when only a comment followed it", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'A remark after her last request');

    $recap = recapFor($thread, $priya);

    expect(array_column($recap['items'], 'kind'))->toBe(['comment']);
});

it('lists a request that began before the viewer left and ended after', function () {
    [$thread, $priya, $jonas] = recapWorld();
    $run = startRecapTurn($thread, recapAsk($thread, $jonas, 'Keep the Lost column'));
    recapSeen($thread, $priya);
    finishRecapTurn($thread, $run, 'The Lost column stays.');

    $items = recapFor($thread, $priya)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['person']['id'])->toBe($jonas->id)
        ->and($items[0]['text'])->toBe('asked for “Keep the Lost column”. Claude: “The Lost column stays.”');
});

it('gives the person their own words when a CI failure was drained into their turn', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    PendingSteeringMessage::queueFor($thread->headTask(), "CI failed on the lint job\nSee the log.", 'ci');
    $run = finishRecapTurn($thread, recapAsk($thread->refresh(), $jonas, 'Keep the Lost column'), 'The Lost column stays.');

    $items = recapFor($thread, $priya)['items'];

    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', 'ci')->exists())->toBeTrue()
        ->and($items)->toHaveCount(1)
        ->and($items[0]['person']['id'])->toBe($jonas->id)
        ->and($items[0]['text'])->toBe('asked for “Keep the Lost column”. Claude: “The Lost column stays.”');
});

it("keeps an outside sender's stored name and no id", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    $run = startRecapTurn($thread, recapAsk($thread, $jonas, 'Keep the Lost column'));
    PendingSteeringMessage::queueFor($thread->headTask(), 'Fix the footer', 'slack', authorName: 'Sam Example');
    finishRecapTurn($thread, $run, 'The Lost column stays.');
    $queued = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    finishRecapTurn($thread, $queued, 'The footer is fixed.');

    $items = recapFor($thread, $priya)['items'];

    expect($items)->toHaveCount(2)
        ->and($items[1]['person']['id'])->toBeNull()
        ->and($items[1]['person']['name'])->toBe('Sam Example')
        ->and($items[1]['text'])->toBe('asked for “Fix the footer”. Claude: “The footer is fixed.”');
});

it("never shows a second outside sender's retry reply as what a failed channel run was asked", function () {
    Queue::fake();
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $jonas, 'Done for Jonas.');
    $task = $thread->refresh()->headTask();
    Repository::factory()->create(['slug' => $task->repo, 'is_active' => true]);
    $run = app(ThreadTurns::class)->start($task, 'Rename the button', null, 'sonnet', TaskRunKind::FollowUp, speaker: TurnSpeaker::outside('Sam Example', 'slack'));
    finishRecapTurn($thread, $run, 'Nothing came of it.', TurnState::Failed);
    $task->refresh()->forceFill(['status' => TaskStatus::Failed])->save();

    app(StoppedTaskReplies::class)->handle($task->refresh(), 'Try again and rename the link', 'slack', 'Elena Costa');

    $failed = collect(recapFor($thread, $priya)['items'])->firstWhere('person.name', 'Sam Example');

    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('author_name', 'Elena Costa')->exists())->toBeTrue()
        ->and($failed['text'])->toBe('asked. The turn failed.');
});

it('lists a reply written after the run finished as its own item, not as what the run was asked', function () {
    Queue::fake();
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $jonas, 'Done for Jonas.');
    $task = $thread->refresh()->headTask();
    Repository::factory()->create(['slug' => $task->repo, 'is_active' => true]);
    $run = app(ThreadTurns::class)->start($task, 'Rename the button', null, 'sonnet', TaskRunKind::FollowUp, speaker: TurnSpeaker::outside('Sam Example', 'slack'));
    finishRecapTurn($thread, $run, 'Nothing came of it.', TurnState::Failed);
    $task->refresh()->forceFill(['status' => TaskStatus::Failed])->save();
    $this->travel(5)->seconds();

    app(StoppedTaskReplies::class)->handle($task->refresh(), "Try again and rename the link\nThanks", 'slack', 'Elena Costa');

    $items = collect(recapFor($thread, $priya)['items']);
    $late = $items->firstWhere('kind', 'message');

    expect($items->firstWhere('person.name', 'Sam Example')['text'])->toBe('asked. The turn failed.')
        ->and($late['person']['name'])->toBe('Elena Costa')
        ->and($late['person']['id'])->toBeNull()
        ->and($late['text'])->toBe('wrote: “Try again and rename the link”')
        ->and($items->where('kind', 'message'))->toHaveCount(1);
});

it('lists a steer from someone else while the run was working as its own message item', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $run = startRecapTurn($thread, recapAsk($thread, $jonas, 'Keep the Lost column'));
    $this->travel(2)->seconds();
    $steer = fn (User $author, string $text, array $extra = []) => ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent, 'text' => $text, 'author_user_id' => $author->id, 'author_name' => $author->name, ...$extra]);
    $steer($elena, "Also fix the footer\nThanks");
    $steer($priya, 'My own steer');
    $steer($elena, 'Card steer', ['note_set' => ['notes' => []]]);
    $steer($elena, 'CI failed', ['source' => 'ci']);
    finishRecapTurn($thread, $run, 'The Lost column stays.');

    $messages = collect(recapFor($thread, $priya)['items'])->where('kind', 'message');

    expect($messages)->toHaveCount(1)
        ->and($messages->first()['person']['id'])->toBe($elena->id)
        ->and($messages->first()['text'])->toBe('wrote: “Also fix the footer”');
});

it('never shows the requester\'s own retry reply as what the failed run was asked', function () {
    Queue::fake();
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $jonas, 'Done for Jonas.');
    $task = $thread->refresh()->headTask();
    Repository::factory()->create(['slug' => $task->repo, 'is_active' => true]);
    $run = app(ThreadTurns::class)->start($task, 'Rename the button', null, 'sonnet', TaskRunKind::FollowUp, speaker: TurnSpeaker::outside('Sam Example', 'slack'));
    finishRecapTurn($thread, $run, 'Nothing came of it.', TurnState::Failed);
    $task->refresh()->forceFill(['status' => TaskStatus::Failed])->save();
    $this->travel(5)->seconds();

    app(StoppedTaskReplies::class)->handle($task->refresh(), 'Try again', 'slack', 'Sam Example');

    $failed = collect(recapFor($thread, $priya)['items'])->firstWhere('person.name', 'Sam Example');

    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('text', 'Try again')->exists())->toBeTrue()
        ->and($failed['text'])->toBe('asked. The turn failed.');
});

it("skips Claude's own follow-up without a closing line and names Claude with one", function () {
    [$thread, $run] = agentFixtureTurn();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    recapComment($thread, $priya, 'Hello');
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    $firstResult = agentFixtureIndexAfter('background-agents-session-state', fn (array $line): bool => ($line['type'] ?? null) === 'result');
    playAgentFixture($thread, 'background-agents-session-state', 0, $firstResult + 1);
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();
    playAgentFixture($thread, 'background-agents-session-state', $firstResult + 1);
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();

    $last = collect(recapFor($thread, $priya)['items'])->last();

    expect($last['person'])->toBeNull()
        ->and($last['text'])->toStartWith('followed up: “Agent B finished too.');

    $followUp = TaskRun::query()->where('kind', TaskRunKind::AgentFollowUp)->sole();
    $followUp->forceFill(['last_result_event' => [...$followUp->last_result_event, 'result' => '']])->save();

    expect(collect(recapFor($thread, $priya)['items'])->pluck('text')->all())->not->toContain($last['text']);
});

/**
 * The decision items of a person who never opened the thread, as [person name, text].
 *
 * @return list<array{0: ?string, 1: string}>
 */
function decisionItemsFor(Thread $thread, User $viewer): array
{
    return collect(recapFor(Thread::query()->findOrFail($thread->id), $viewer)['items'] ?? [])->where('kind', 'decision')->map(fn (array $item): array => [$item['person']['name'] ?? null, $item['text']])->values()->all();
}

it('lists a decision a person raised and then settled', function () {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([['Sam Example', "raised a decision: Jonas's request would undo Priya's."]]);

    chooseDecision($thread, $sam, ThreadDecision::query()->sole(), 'first')->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([['Sam Example', "chose Priya's first."]]);
});

it('lists a decision Claude raised, one that waits for a pick, and the pick', function () {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    expect(decisionItemsFor($thread, $elena))->toBe([[null, "raised a decision: Jonas's request would undo Priya's."]]);

    chooseDecision($thread, $sam, $decision, 'both')->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([[null, 'is waiting for a pick: variant A for Priya, B for Jonas.']]);

    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build);
    finishRecapTurn($thread, $build, 'Built both.');
    pickVariant($thread, $sam, $decision, 'b')->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([['Sam Example', 'picked B.']]);
});

it('lists a mix of the two variants', function () {
    [$thread, , , $sam, $decision] = decisionWithVariants();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    pickVariant($thread, $sam, $decision, 'mix', 'B with the order of A')->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([['Sam Example', 'asked for a mix of the two variants.']]);
});

it('builds the recap in a fixed number of queries', function () {
    $count = function (int $requests, int $comments, int $people, int $notes, int $decisions): int {
        [$thread, $priya, $jonas] = recapWorld();
        $others = User::factory()->count($people - 2)->create();
        recapComment($thread, $jonas, 'Welcome');
        recapSeen($thread, $priya);

        foreach (range(1, $notes) as $number) {
            postNote($thread, $number % 2 === 0 ? $jonas : ($others[0] ?? $jonas), notePayload("Note {$number}", $number * 10, ["line {$number}"]))->assertCreated();
        }

        foreach (range(1, $requests) as $number) {
            recapFinishedAsk($thread, $jonas, "Result {$number}.");
        }

        foreach (range(1, $comments) as $number) {
            recapComment($thread, $others[($number - 1) % max(1, $others->count())] ?? $jonas, "Comment {$number}");
        }

        ThreadDecision::factory()->count($decisions)->create(['thread_id' => $thread->id, 'event_sequence' => $thread->event_sequence + 1]);
        $run = startRecapTurn($thread, recapAsk($thread, $jonas, 'Stop this one'));
        PendingSteeringMessage::queueFor($thread->headTask(), 'Fix the footer', 'slack', authorName: 'Sam Example');
        app(ThreadTurns::class)->stop($thread->refresh(), $others->first() ?? $jonas);

        $runs = recapRuns($thread);
        recapFresh($thread);

        [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, $runs));

        expect($recap)->not->toBeNull();

        return $queries;
    };

    $small = $count(1, 1, 2, 1, 1);
    $large = $count(6, 12, 4, 9, 4);

    expect($large)->toBe($small)->and($large)->toBeLessThanOrEqual(7);
});

it('lists a request that waited in the queue once, as what the run was asked, not also as a message from Jonas', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $this->travel(2)->seconds();
    $first = startRecapTurn($thread, recapAsk($thread, $elena, 'Keep the Lost column'));
    YakTask::query()->whereKey($thread->headTask()->id)->update(['status' => TaskStatus::Success->value]);
    app(ThreadMessageSender::class)->send($thread->refresh(), $jonas, new ThreadMessageInput('Group the board by owner', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    finishRecapTurn($thread, $first, 'The Lost column stays.');
    app(QueuedMessageRunner::class)->afterTurn($first->refresh());
    $second = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    expect($second->id)->not->toBe($first->id);
    finishRecapTurn($thread, $second, 'Grouped by owner.');

    $items = collect(recapFor($thread, $priya)['items']);

    expect($items->where('kind', 'message'))->toHaveCount(0)
        ->and($items->pluck('text')->filter(fn (string $text): bool => str_contains($text, 'Group the board by owner')))->toHaveCount(1);
});

it('lists a withdrawn decision with who took it back, and without a name when the account is gone', function () {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    $decision = ThreadDecision::query()->sole();

    test()->actingAs($sam)->postJson(route('threads.decisions.withdraw', [$thread, $decision]))->assertOk();

    expect(decisionItemsFor($thread, $elena))->toBe([['Sam Example', "withdrew the decision: Jonas's request would undo Priya's."]]);

    $decision->forceFill(['withdrawn_by_user_id' => null])->save();

    expect(decisionItemsFor($thread, $elena)[0][1])->toBe("withdrew the decision: Jonas's request would undo Priya's.");
});
