<?php

use App\Enums\DecisionPick;
use App\Enums\QueuePauseReason;
use App\Enums\SteeringMode;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Http\Resources\ThreadRecapData;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Services\Plans\ChoiceOffers;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../../Support/DecisionHelpers.php';
require_once __DIR__ . '/../Notes/NoteTestHelpers.php';

it('holds a waiting request on a card and pauses the queue', function () {
    [$thread, $priya, $jonas, $sam] = decisionWorld(isRunning: false);

    $response = raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    $decision = $response->json('decision');
    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->sole();
    $participant = ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $sam->id)->sole();

    expect($decision['state'])->toBe('open')
        ->and($decision['first']['person']['firstName'])->toBe('Priya')
        ->and($decision['second']['person']['firstName'])->toBe('Jonas')
        ->and($decision['first']['isDone'])->toBeTrue()
        ->and($decision['raisedBy']['firstName'])->toBe('Sam')
        ->and($decision['reason'])->toBe('Both change how the board is grouped.')
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and($event->payload)->toEqual($decision)
        ->and($participant->created_at->lte($event->created_at))->toBeTrue()
        ->and(ThreadDecision::query()->sole()->event_sequence)->toBe($event->sequence);
});

it('pairs a request with the work in progress of another person', function () {
    [$thread, , , $sam] = decisionWorld();
    $running = decisionRunningTurn($thread);

    $decision = raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk()->json('decision');

    expect($decision['first']['isDone'])->toBeFalse()
        ->and($decision['first']['text'])->toBe('Group the board by stage')
        ->and(ThreadDecision::query()->sole()->first_task_run_id)->toBe($running->id);
});

it('refuses a second decision while one is open', function () {
    [$thread, , , $sam] = decisionWorld();
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertStatus(409)->assertJson(['error' => 'decision_open', 'message' => 'A decision is already open. Answer it first.']);

    expect(ThreadDecision::query()->count())->toBe(1);
});

it('refuses a note set, a channel request and a text of Yak itself', function () {
    [$thread, , $jonas, $sam] = decisionWorld();
    postNote($thread, $jonas)->assertCreated();
    sendNotes($thread, $jonas)->assertOk();
    $noteSet = PendingSteeringMessage::queuedRequestsFor($thread)->whereNotNull('note_set')->sole();
    $channel = PendingSteeringMessage::queueFor($thread->headTask(), 'Please group by region', 'slack', authorName: 'Elena Costa');
    $automation = PendingSteeringMessage::queueFor($thread->headTask(), 'Look at the failed jobs', PendingSteeringMessage::AUTOMATION_SOURCE, authorUserId: $jonas->id);
    $news = PendingSteeringMessage::queueFor($thread->headTask(), 'The connection Metabase is ready.', 'system');

    raiseByHand($thread, $sam, $noteSet)->assertStatus(409)->assertJson(['error' => 'not_holdable', 'message' => 'This request cannot be held for a decision.']);
    raiseByHand($thread, $sam, $channel)->assertStatus(409)->assertJson(['error' => 'not_holdable']);
    raiseByHand($thread, $sam, $automation)->assertStatus(409)->assertJson(['error' => 'not_holdable']);
    raiseByHand($thread, $sam, $news)->assertStatus(409)->assertJson(['error' => 'not_holdable']);

    // The page offers the button only where the server says yes.
    $canRaise = array_column(ThreadQueuedMessagesData::for($thread->refresh(), $sam), 'canRaise', 'id');
    expect($canRaise[$noteSet->id])->toBeFalse()
        ->and($canRaise[$channel->id])->toBeFalse()
        ->and($canRaise[$automation->id])->toBeFalse()
        ->and($canRaise[$news->id])->toBeFalse()
        ->and($canRaise)->toContain(true)
        ->and($channel->starts_as)->toBe(PendingSteeringMessage::STARTS_AS_FOLLOW_UP_TASK)
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and($thread->refresh()->queue_paused_reason)->toBeNull();
});

it('refuses when nobody else asked for anything', function () {
    [$thread, $jonas, $sam] = decisionWorldWithoutCounterpart();

    raiseByHand($thread, $jonas, heldDecisionRequest($thread))->assertStatus(409)->assertJson(['error' => 'no_counterpart', 'message' => 'There is no request from someone else to weigh this against.']);

    expect(ThreadDecision::query()->count())->toBe(0)
        ->and($thread->refresh()->queue_paused_reason)->not->toBe(QueuePauseReason::Decision);
});

it('does not start the held request when the running turn completes', function () {
    [$thread, , , $sam] = decisionWorld();
    $running = decisionRunningTurn($thread);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    finishRecapTurn($thread, $running, 'Grouped it by stage.');

    expect($running->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $running->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(1)
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('refuses Resume, Remove and a switch to steer of the held request with the sentence', function () {
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();
    $runs = TaskRun::query()->where('thread_id', $thread->id)->count();
    $sentence = 'This request waits for a decision. Answer the decision first.';

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect()->assertSessionHas('error', $sentence);
    $this->actingAs($jonas)->delete(route('threads.queued-messages.destroy', [$thread, $held->id]))->assertRedirect()->assertSessionHas('error', $sentence);
    $this->actingAs($jonas)->patch(route('threads.queued-messages.update', [$thread, $held->id]), ['mode' => 'steer'])->assertRedirect()->assertSessionHas('error', $sentence);

    expect(PendingSteeringMessage::query()->whereKey($held->id)->firstOrFail()->mode)->toBe(SteeringMode::Queue)
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe($runs);
});

it('keeps the pause when nothing else waits and a stop happens', function () {
    [$thread, $priya, , $sam] = decisionWorld();
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    $this->actingAs($sam)->post(route('threads.stop', $thread))->assertRedirect();

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);

    PendingSteeringMessage::query()->delete();
    DB::transaction(fn () => app(ThreadQueue::class)->clearWhenNothingWaits($thread->newQuery()->lockForUpdate()->findOrFail($thread->id)));

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('does not let a typed message answer the decision', function () {
    [$thread, , $jonas, $sam] = decisionWorld();
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    $this->actingAs($jonas)->post(route('threads.messages.store', $thread), ['message' => 'Also colour the stages', 'send_key' => (string) Str::uuid()])->assertRedirect();

    expect(ThreadDecision::query()->sole()->state->value)->toBe('open')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(2)
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('tells both requesters, never the raiser', function () {
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    $push = FakePushEndpoint::install();
    [$thread, $priya, $jonas, $sam] = decisionWorld();
    foreach ([$priya, $jonas, $sam] as $person) {
        $push->subscription($person);
    }

    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    $decision = ThreadDecision::query()->sole();
    $body = "Sam raised a decision: Jonas's request would undo Priya's";

    foreach ([$priya, $jonas] as $person) {
        $sent = Notification::sent($person, ThreadPushNotification::class);
        expect($sent)->toHaveCount(1)
            ->and($sent->first()->payload['event'])->toBe('decision')
            ->and($sent->first()->payload['body'])->toBe($body)
            ->and($sent->first()->payload['tag'])->toBe("decision-{$decision->id}");
    }

    expect(Notification::sent($sam, ThreadPushNotification::class))->toHaveCount(0);
});

it('answers a person who cannot see the thread, and a decision of another thread, with 404', function () {
    [$thread, , , $sam] = decisionWorld();
    $thread->forceFill(['visibility' => 'private'])->save();
    $stranger = User::factory()->create();

    raiseByHand($thread, $stranger, heldDecisionRequest($thread))->assertNotFound();
    expect(ThreadDecision::query()->count())->toBe(0);
});

it('labels the paused queue', function () {
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    $queued = ThreadQueuedMessagesData::for($thread->refresh(), $jonas);

    $queue = ThreadQueueData::for($thread, $jonas, $queued);

    expect($queue['state'])->toBe('paused')
        ->and($queue['pause']['reason'])->toBe('decision')
        ->and($queue['pause']['label'])->toBe('Paused: waiting for a decision')
        ->and($queue['pause']['canResume'])->toBeFalse()
        ->and($queue['pause']['by']['firstName'])->toBe('Sam');
});

it('refuses to switch, remove or resume through the services too', function () {
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();

    $refusals = [
        fn () => app(ThreadQueue::class)->resume($thread->refresh(), $jonas),
        fn () => app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $held->id, $jonas),
    ];

    foreach ($refusals as $call) {
        try {
            $call();
            $refused = null;
        } catch (ThreadActionRefused $exception) {
            $refused = $exception;
        }

        expect($refused?->errorCode)->toBe('decision_waits')->and($refused->status)->toBe(409);
    }
});

it('refuses the phone app to remove or switch a request an open decision holds', function () {
    require_once __DIR__ . '/../../../Support/AppApiHelpers.php';
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();
    $path = appThreadPath($thread, "/queued-messages/{$held->uuid}");

    $this->deleteJson($path, [], phoneHeadersFor($jonas))->assertStatus(409)->assertJson(['error' => 'decision_waits', 'message' => 'This request waits for a decision. Answer the decision first.']);
    $this->patchJson($path, ['mode' => 'steer'], phoneHeadersFor($jonas))->assertStatus(409)->assertJson(['error' => 'decision_waits']);
});

it('refuses a text edit of the held request through the web route and leaves the row unchanged', function () {
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();

    $this->actingAs($jonas)->patch(route('threads.queued-messages.update', [$thread, $held->id]), ['text' => 'Delete the whole board'])
        ->assertRedirect()->assertSessionHas('error', 'This request waits for a decision. Answer the decision first.');

    expect($held->refresh()->text)->toBe('Group the board by owner')
        ->and(ThreadQueuedMessagesData::for($thread->refresh(), $jonas)[0])->toMatchArray(['canEditText' => false, 'canSwitch' => false, 'canRemove' => false]);
});

it('refuses the phone app a text edit of the held request', function () {
    require_once __DIR__ . '/../../../Support/AppApiHelpers.php';
    [$thread, , $jonas, $sam] = decisionWorld(isRunning: false);
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();

    $this->patchJson(appThreadPath($thread, "/queued-messages/{$held->uuid}"), ['text' => 'Delete the whole board'], phoneHeadersFor($jonas))
        ->assertStatus(409)->assertJson(['error' => 'decision_waits']);

    expect($held->refresh()->text)->toBe('Group the board by owner');
});

it('a choice that Yak offers while a clash is open leaves the clash in charge of the queue', function () {
    [$thread, $priya, , $sam] = decisionWorld();
    $held = heldDecisionRequest($thread);
    raiseByHand($thread, $sam, $held)->assertOk();
    offerBoardChoice($thread);
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $row = collect(ThreadQueuedMessagesData::for($thread->refresh(), $sam))->firstWhere('id', $held->id);
    $items = collect(ThreadRecapData::for(recapFresh($thread), $elena, recapRuns($thread))['items'])->where('kind', 'decision')->pluck('text');

    expect([$row['canRemove'], $row['canEditText'], $row['canSwitch']])->toBe([false, false, false])
        ->and(ThreadDecisions::openFor($thread)?->kind)->toBe('conflict')
        ->and(ClearCommand::isBlockedByDecision($thread))->toBeTrue()
        ->and($items->all())->toContain('is waiting for a pick: A, List, or B, Cards.');
});

it('the recap and the push name the page that a person picked', function () {
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    [$thread, $priya, $jonas] = decisionWorld();
    FakePushEndpoint::install()->subscription($priya);
    offerBoardChoice($thread);
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    app(ThreadDecisions::class)->pick($thread->refresh(), ThreadDecision::query()->sole(), $jonas, DecisionPick::B, null);

    expect(collect(ThreadRecapData::for(recapFresh($thread), $elena, recapRuns($thread))['items'])->where('kind', 'decision')->pluck('text')->all())->toBe(['picked Cards.'])
        ->and(Notification::sent($priya, ThreadPushNotification::class)->pluck('payload.body')->all())->toContain('Jonas picked Cards');
});

function offerBoardChoice(Thread $thread): void
{
    foreach (['list.html', 'cards.html'] as $name) {
        Artifact::factory()->shared()->create(['yak_task_id' => $thread->headTask()->id, 'filename' => $name]);
    }

    app(ChoiceOffers::class)->offer($thread->refresh(), ['question' => 'Which board?', 'first' => ['title' => 'List', 'path' => 'list.html'], 'second' => ['title' => 'Cards', 'path' => 'cards.html']]);
}
