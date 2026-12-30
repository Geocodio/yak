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
    decisionTurn($world, $world->priya, 'Group the board by stage');
    decisionFile($world, null, 'board.html');
    $row = decisionWaiting($world, $world->priya, 'Also sort each stage by value');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->actingAs($world->priya)->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $row->id, 'reason' => 'They clash.'])->assertStatus(409)->assertJson(['error' => 'no_counterpart']);
    $this->get(route('threads.show', $world->thread))->assertOk();
    $thread = decisionThreadOf($world);
    ThreadQueueData::for($thread, $world->priya, ThreadQueuedMessagesData::for($thread, $world->priya));
    ThreadSharedFilesData::for($thread);
    app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $row->id, $world->priya);

    expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_decisions'))))->toBe([])
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->where('type', 'decision')->count())->toBe(0);
});
