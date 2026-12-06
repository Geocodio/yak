<?php

use App\Enums\TaskRunKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRecapData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadView;
use App\Models\User;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../Support/RecapHelpers.php';
require_once __DIR__ . '/Notes/NoteTestHelpers.php';
require_once __DIR__ . '/../../Support/AgentFixtureHelpers.php';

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
        ->and($recap['items'][0]['text'])->toBe('asked. Claude: “The Won column is now Closed.”')
        ->and($recap['since'])->toBe($view->last_seen_at->toIso8601String())
        ->and($recap['afterSequence'])->toBe($view->last_read_sequence)
        ->and($recap['hasEarlier'])->toBeFalse();
});

it('names who stopped it', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapSeen($thread, $priya);
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Keep the Lost column'));
    app(ThreadTurns::class)->stop($thread->refresh(), $priya);
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $forElena = collect(recapFor($thread, $elena)['items'])->firstWhere('person.id', $jonas->id);
    $forPriya = recapFor($thread, $priya)['items'][0];

    expect($forElena['text'])->toBe('asked. Stopped by Priya.')
        ->and($forPriya['person']['id'])->toBe($jonas->id)
        ->and($forPriya['text'])->toBe('asked. Stopped by you.');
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
    'failed' => [TurnState::Failed, 'asked. The turn failed.'],
    'running' => [null, 'asked. Claude is working on it.'],
]);

it("lists the viewer's own request that finished while they were away", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapFinishedAsk($thread, $priya, 'The footer is fixed.');

    $items = recapFor($thread, $priya)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['person']['id'])->toBe($priya->id)
        ->and($items[0]['text'])->toBe('asked. Claude: “The footer is fixed.”');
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
        ->and(end($recap['items'])['text'])->toBe('asked. Claude: “Result 6.”')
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
        ->and($queries)->toBe(4);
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
        ->and($items[0]['text'])->toBe('asked. Claude: “The Lost column stays.”');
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
        ->and($items[1]['text'])->toBe('asked. Claude: “The footer is fixed.”');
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

it('builds the recap in a fixed number of queries', function () {
    $count = function (int $requests, int $comments, int $people, int $notes): int {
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

        $run = startRecapTurn($thread, recapAsk($thread, $jonas, 'Stop this one'));
        PendingSteeringMessage::queueFor($thread->headTask(), 'Fix the footer', 'slack', authorName: 'Sam Example');
        app(ThreadTurns::class)->stop($thread->refresh(), $others->first() ?? $jonas);

        $runs = recapRuns($thread);
        recapFresh($thread);

        [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($thread, $priya, $runs));

        expect($recap)->not->toBeNull();

        return $queries;
    };

    $small = $count(1, 1, 2, 1);
    $large = $count(6, 12, 4, 9);

    expect($large)->toBe($small)->and($large)->toBeLessThanOrEqual(5);
});
