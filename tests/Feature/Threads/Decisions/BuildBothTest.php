<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\QueuePauseReason;
use App\Http\Resources\ThreadSharedFilesData;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/DecisionHelpers.php';

/**
 * Claude raised a decision on Jonas's request in a thread where Priya's finished request wrote `board.html`, and the
 * raising turn ended.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: ThreadDecision, 5: TaskRun}
 */
function openSharedFileDecision(): array
{
    [$thread, $priya, $jonas, $sam, , $running] = decisionWorldWithSharedFile();
    raiseThroughClaude($thread);
    finishRecapTurn($thread, $running, 'Raised a decision.');

    return [$thread->refresh(), $priya, $jonas, $sam, ThreadDecision::query()->sole(), $running->refresh()];
}

/**
 * The two variants the build turn wrote, collected the way any shared file is.
 *
 * @return array<string, Artifact>
 */
function collectVariants(Thread $thread, TaskRun $build, array $names = ['board.variant-a.html', 'board.variant-b.html']): array
{
    $html = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));

    return collectSharedFiles($thread, array_fill_keys($names, $html), $build);
}

it('knows its shared file', function () {
    [$thread] = decisionWorldWithSharedFile();
    raiseThroughClaude($thread);
    $payload = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->latest('sequence')->firstOrFail()->payload;

    expect($payload['outputKind'])->toBe('shared_file')
        ->and($payload['file']['fileName'])->toBe('board.html')
        ->and($payload['first']['version'])->toBe(1)
        ->and($payload['variants'])->toBe(['a' => 'board.variant-a.html', 'b' => 'board.variant-b.html']);
});

it('starts one turn for Jonas with the variant block and keeps the queue paused', function () {
    [$thread, , $jonas, $sam, $decision, $raising] = openSharedFileDecision();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    chooseDecision($thread, $sam, $decision, 'both')->assertOk()->assertJsonPath('decision.state', 'variants')->assertJsonPath('decision.choice', 'both');
    $started = runsAfter($thread, $raising);
    app(ThreadMessageSender::class)->send($thread->refresh(), $elena, new ThreadMessageInput('Add a footer', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    finishRecapTurn($thread, $started[0], 'Built both.');
    app(QueuedMessageRunner::class)->afterTurn($started[0]->refresh());

    expect($started)->toHaveCount(1)
        ->and(TurnRequester::userIdOf($started[0]))->toBe($jonas->id)
        ->and($started[0]->prompt)->toContain('The team chose to build both. Leave board.html as it is and write two new shared files: board.variant-a.html')
        ->and($started[0]->prompt)->toContain('[Yak: request from Jonas Lund]')
        ->and(runsAfter($thread, $started[0]))->toBe([])
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(1)
        ->and($decision->refresh()->state->value)->toBe('variants');
});

it('waits for a running turn and then starts the build exactly once', function () {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    app(ThreadMessageSender::class)->send($thread->refresh(), $elena, new ThreadMessageInput('Add a footer', null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $elenasRun = decisionRunningTurn($thread);

    chooseDecision($thread->refresh(), $sam, $decision, 'both')->assertOk();

    expect($elenasRun->id)->toBeGreaterThan($raising->id)
        ->and(runsAfter($thread, $elenasRun))->toBe([]);

    finishRecapTurn($thread, $elenasRun, 'Added a footer.');
    app(QueuedMessageRunner::class)->afterTurn($elenasRun->refresh());
    app(QueuedMessageRunner::class)->afterTurn($elenasRun->refresh());
    $builds = runsAfter($thread, $elenasRun);

    expect($builds)->toHaveCount(1)
        ->and($builds[0]->prompt)->toContain('The team chose to build both')
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('collects the two variant files like any shared file, asked by both people', function () {
    [$thread, $priya, $jonas, $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];

    $files = collectVariants($thread, $build);
    finishRecapTurn($thread, $build, 'Built both.');
    $listed = collect(ThreadSharedFilesData::for(recapFresh($thread)))->keyBy('name');

    expect(array_keys($files))->toBe(['board.variant-a.html', 'board.variant-b.html'])
        ->and($listed['board.variant-a.html']['keptFromVersion'])->not->toBeNull()
        ->and(array_column($listed['board.variant-a.html']['askedBy'], 'name'))->toBe(['Jonas Lund', 'Priya Nair'])
        ->and(array_column($listed['board.variant-b.html']['askedBy'], 'id'))->toBe([$jonas->id, $priya->id])
        ->and(array_column($listed['board.html']['askedBy'], 'name'))->not->toContain('Jonas Lund');
});

it('keeps the decision waiting for a pick when the build is stopped', function () {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();

    test()->actingAs($sam)->post(route('threads.stop', $thread))->assertRedirect();

    expect($decision->refresh()->state->value)->toBe('variants')
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(runsAfter($thread, $raising))->toHaveCount(1);
});

it('lists shared files in a fixed number of queries however many decision runs there are', function () {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build);
    finishRecapTurn($thread, $build, 'Built both.');
    [, $small] = countingQueries(fn () => ThreadSharedFilesData::for(recapFresh($thread)));
    $card = ThreadTurnMessage::query()->where('task_run_id', $build->id)->whereNotNull('decision')->firstOrFail()->decision;

    foreach (range(1, 3) as $round) {
        $run = finishRecapTurn($thread, recapAsk(recapFresh($thread), $sam, "Change the board {$round}"), 'Done.');
        ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['decision' => json_encode($card)]);
        collectVariants($thread, $run, ["board.variant-a{$round}.html", "board.variant-b{$round}.html"]);
    }

    [$listed, $large] = countingQueries(fn () => ThreadSharedFilesData::for(recapFresh($thread)));

    expect(count($listed))->toBe(9)
        ->and($large)->toBe($small);
});

it('runs no decisions query for one person', function () {
    require_once __DIR__ . '/../Notes/NoteTestHelpers.php';
    [$thread] = sharedFileNotesWorld();

    DB::flushQueryLog();
    DB::enableQueryLog();
    ThreadSharedFilesData::for($thread);
    $statements = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_turn_messages') || str_contains($sql, 'thread_decisions'))))->toBe([]);
});
