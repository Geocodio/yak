<?php

use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Http\Resources\ThreadSharedFilesData;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Services\Threads\QueuedMessages;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/DecisionFixtures.php';

it('lets one person alone raise nothing and runs no decisions query for them', function () {
    $world = decisionFixture(['shared_work_started_at' => null]);
    $run = decisionTurn($world, $world->priya, 'Group the board by stage');
    // A file a turn wrote: the lookup of who asked for that turn is for decisions, so it must not run either.
    decisionFile($world, $run, 'board.html');
    $row = decisionWaiting($world, $world->priya, 'Also sort each stage by value');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->actingAs($world->priya)->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $row->id, 'reason' => 'They clash.'])->assertStatus(409)->assertJson(['error' => 'no_counterpart']);
    $this->get(route('threads.show', $world->thread))->assertOk();
    $thread = decisionThreadOf($world);
    ThreadQueueData::for($thread, $world->priya, ThreadQueuedMessagesData::for($thread, $world->priya));
    $before = count($statements);
    ThreadSharedFilesData::for($thread);
    $forFiles = array_slice($statements, $before);
    app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $row->id, $world->priya);

    // The sidebar finds the error threads of the whole team, and one that waits for a pick is among them. That reads threads, not the decisions of this one.
    $ofThisThread = array_filter($statements, fn (string $sql): bool => preg_match('/^select .threads.\.\*.*merge_keeps_open/s', $sql) !== 1);

    expect(array_values(array_filter($ofThisThread, fn (string $sql): bool => str_contains($sql, 'thread_decisions'))))->toBe([])
        ->and(array_values(array_filter($forFiles, fn (string $sql): bool => str_contains($sql, 'thread_turn_messages'))))->toBe([])
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->where('type', 'decision')->count())->toBe(0);
});
