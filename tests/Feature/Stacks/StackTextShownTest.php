<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Http\Resources\ThreadRecapData;
use App\Jobs\DeliverStackNoteJob;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;

require_once __DIR__ . '/../../Support/DecisionHelpers.php';
require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/**
 * Priya's first request is done and Jonas has worked in the thread too; a sub-thread that Priya asked for has finished.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: Thread}
 */
function stackNewsReportWorld(): array
{
    [$thread, $priya, $jonas] = recapWorld();
    YakTask::query()->whereKey($thread->headTask()->id)->update(['status' => TaskStatus::Success->value]);
    recapFinishedAsk($thread, $jonas, 'Changed it.');
    $child = Thread::factory()->child($thread)->create(['name' => 'website']);
    YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $priya->id]);

    return [$thread->refresh(), $priya, $jonas, $child];
}

/**
 * The sub-thread's result reaches the main thread the way Yak sends it: a turn of its own when the thread is free.
 */
function stackNewsDeliverReport(Thread $thread, Thread $child): TaskRun
{
    StackThreadMessage::factory()->create(['root_thread_id' => $thread->id, 'from_thread_id' => $child->id, 'to_thread_id' => $thread->id, 'kind' => StackThreadMessageKind::Result, 'text' => 'The footer is done', 'queued_at' => now()]);
    app(StackResultBatcher::class)->deliverFor($thread->refresh(), true);

    return decisionRunningTurn($thread);
}

/**
 * The same result joins the turn that runs now.
 */
function stackNewsJoinReport(Thread $thread, Thread $child): ThreadTurnMessage
{
    app(ThreadCommands::class)->shouldReceive('steer')->andReturn(true);
    stackNewsDeliverReport($thread, $child);

    return ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->where('source', 'stack')->sole();
}

it('shows a report turn as results of sub-threads and weighs a decision against what a person asked', function (): void {
    [$thread, , $jonas, $child] = stackNewsReportWorld();
    startRecapTurn($thread, stackNewsDeliverReport($thread, $child));
    $waiting = stackNewsSayAfterTurn($thread, $jonas, 'Then the header');

    $queued = ThreadQueuedMessagesData::for($thread->refresh(), $jonas);
    $workingFor = ThreadQueueData::for($thread, $jonas, $queued)['workingFor'];
    raiseByHand($thread, $jonas, $waiting)->assertOk();

    expect($workingFor['person']['name'])->toBe('Priya Nair')
        ->and($workingFor['text'])->toBe('Results from sub-threads')
        ->and(ThreadDecision::query()->sole()->only(['first_text', 'first_is_done']))->toBe(['first_text' => $thread->headTask()->description, 'first_is_done' => true]);
});

it('names each waiting text between threads in one line', function () {
    [$thread, $priya, $jonas, $child] = stackNewsReportWorld();
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Explain the board'));
    $child->forceFill(['messages_paused_at' => null])->save();

    stackNewsDeliverReport($thread, $child);
    app(StackMessenger::class)->send($child, $thread->refresh(), 'Which colour?', StackThreadMessageKind::Question);
    $note = app(StackMessenger::class)->sendFromPerson($child, $thread, 'Priya Nair dropped sub-thread "website".', $priya);
    (new DeliverStackNoteJob($note->id))->handle(app(StackMessenger::class));

    expect(array_column(ThreadQueuedMessagesData::for($thread->refresh(), $jonas), 'text'))->toBe(['Results from sub-threads', 'Message from website', 'Note about a sub-thread']);
});

it('recaps a report turn as Yak following up, not as words of the person', function () {
    [$thread, $priya, $jonas, $child] = stackNewsReportWorld();
    recapSeen($thread, $jonas);
    finishRecapTurn($thread, stackNewsDeliverReport($thread, $child), 'The footer and the board are ready.');

    $items = ThreadRecapData::for(recapFresh($thread), $jonas, recapRuns($thread))['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['person'])->toBeNull()
        ->and($items[0]['text'])->toBe('followed up: “The footer and the board are ready.”');
});

it('leaves the running turn as it was asked when a report joins it', function () {
    [$thread, $priya, $jonas, $child] = stackNewsReportWorld();
    recapSeen($thread, $jonas);
    $run = startRecapTurn($thread, recapAsk($thread, $priya, 'Sort the cards'));
    $report = stackNewsJoinReport($thread, $child);
    stackNewsSayAfterTurn($thread, $jonas, 'Then the header');

    $queued = ThreadQueuedMessagesData::for($thread->refresh(), $jonas);
    expect(ThreadQueueData::for($thread, $jonas, $queued)['workingFor']['text'])->toBe('Sort the cards');

    PendingSteeringMessage::query()->where('source', 'thread')->delete();
    foreach (['started', 'completed'] as $state) {
        pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $report->uuid, 'state' => $state]);
    }
    finishRecapTurn($thread, $run, 'Sorted.');
    $texts = array_column(ThreadRecapData::for(recapFresh($thread), $jonas, recapRuns($thread))['items'], 'text');

    expect($texts)->toBe(['asked for “Sort the cards”. Yak: “Sorted.”']);
});

it('counts a report as the steer of nobody', function () {
    [$thread, , , $child] = stackNewsReportWorld();
    $run = startRecapTurn($thread, app(ThreadTurns::class)->start($thread->headTask(), 'The CI failed.', null, 'sonnet', shownText: ''));
    $report = stackNewsJoinReport($thread, $child);
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $report->uuid, 'state' => 'completed']);
    finishRecapTurn($thread, $run, 'Fixed.');

    expect($report->task_run_id)->toBe($run->id)
        ->and(collect(recapRuns($thread))->firstWhere('runId', (string) $run->id)['steeredBy'])->toBe([]);
});

it('refuses to hold a report on a decision', function () {
    [$thread, , $jonas, $child] = stackNewsReportWorld();
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Explain the board'));
    stackNewsDeliverReport($thread, $child);

    raiseByHand($thread, $jonas, PendingSteeringMessage::query()->where('source', 'stack')->sole())->assertStatus(409)->assertJson(['error' => 'not_holdable']);
});

it('keeps the line of a report that a person moves and reads it as the words of Yak', function () {
    [$thread, $priya, $jonas, $child] = stackNewsReportWorld();
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Explain the board'));
    $waiting = stackNewsSayAfterTurn($thread, $jonas, 'Then the header');
    stackNewsDeliverReport($thread, $child);
    $report = PendingSteeringMessage::query()->where('source', 'stack')->sole();

    $this->actingAs($jonas)->put(route('threads.queue.order', $thread), ['ids' => [$report->id, $waiting->id]])->assertRedirect();

    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get()->firstWhere('payload.kind', 'queue.reordered')->payload['text'])->toBe('Results from sub-threads');

    $this->actingAs($priya)->post(route('threads.stop', $thread));
    startRecapTurn($thread, recapAsk($thread, $priya, 'Read it'));
    $read = app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall('read-1', 'read_thread', ['thread' => $thread->public_id, 'part' => 'messages']))->content;

    expect($read)->not->toContain('Priya Nair: [Results from sub-threads');
});

/**
 * The person's request waits behind the running turn.
 */
function stackNewsSayAfterTurn(Thread $thread, User $person, string $text): PendingSteeringMessage
{
    return app(ThreadTurns::class)->steer($thread->refresh(), $text, $person, null, null, 'thread', null, true);
}
