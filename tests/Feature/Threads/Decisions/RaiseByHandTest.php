<?php

use App\Enums\QueuePauseReason;
use App\Enums\SteeringMode;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Services\Plans\ChoiceOffers;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/DecisionFixtures.php';

it('holds a waiting request on a card, pauses the queue and tells both requesters', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $pushes = decisionPushes();
    [$world, $first, $row] = decisionClash();

    $payload = $this->actingAs($world->sam)->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $row->id, 'reason' => 'Both change how the board is grouped.'])->assertOk()->json('decision');

    $decision = ThreadDecision::query()->sole();
    $event = ThreadEvent::query()->where('thread_id', $world->thread->id)->where('type', 'decision')->sole();
    $thread = decisionThreadOf($world);

    expect($payload)->toEqual($event->payload)
        ->and($payload['state'])->toBe('open')
        ->and($payload['raisedBy']['firstName'])->toBe('Sam')
        ->and($payload['first']['person']['id'])->toBe($world->priya->id)
        ->and($payload['first']['text'])->toBe('Group the board by stage')
        ->and($payload['first']['isDone'])->toBeTrue()
        ->and($payload['second']['person']['id'])->toBe($world->jonas->id)
        ->and($payload['second']['text'])->toBe('Group the board by owner')
        ->and($payload['reason'])->toBe('Both change how the board is grouped.')
        ->and($payload['outputKind'])->toBe('code')
        ->and($decision->event_sequence)->toBe($event->sequence)
        ->and($decision->raised_by_user_id)->toBe($world->sam->id)
        ->and($decision->raised_by_name)->toBe('Sam Example')
        ->and(decisionPagesAreCurrent($world))->toBeTrue()
        ->and($decision->first_task_run_id)->toBe($first->id)
        ->and($decision->task_run_id)->toBeNull()
        ->and($decision->second_source)->toBe('thread')
        ->and($decision->pending_steering_message_id)->toBe($row->id)
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and($thread->queue_paused_by_user_id)->toBe($world->sam->id)
        ->and(ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $world->sam->id)->value('position'))->toBe(3)
        ->and($pushes->getArrayCopy())->toBe([[['Jonas Lund', 'Priya Nair'], "Sam raised a decision: Jonas's request would undo Priya's", "decision-{$decision->id}"]]);

    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type === 'decision');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type !== 'decision');
});

it('pairs a request with the running turn of another person, as work that is not done', function () {
    [$world, , $row] = decisionClash();
    $running = decisionTurn($world, $world->priya, 'Colour the stages', TurnState::Running);
    $pushes = decisionPushes();

    $decision = app(ThreadDecisions::class)->raiseByHand($world->thread, $world->jonas, $row->id, 'Both change the board.');

    expect($decision->first_task_run_id)->toBe($running->id)
        ->and($decision->task_run_id)->toBe($running->id)
        ->and($decision->first_text)->toBe('Colour the stages')
        ->and($decision->first_is_done)->toBeFalse()
        ->and($pushes[0][0])->toBe(['Priya Nair']);
});

it('refuses a request that cannot be held and offers the button only where it can', function () {
    [$world, , $held] = decisionClash();
    $noteSet = decisionWaiting($world, $world->jonas, 'Notes');
    $noteSet->forceFill(['note_set' => ['notes' => []]])->save();
    $refused = [
        $noteSet,
        decisionWaiting($world, null, 'Please group by region', 'slack', 'Elena Costa'),
        decisionWaiting($world, $world->jonas, 'Look at the failed jobs', PendingSteeringMessage::AUTOMATION_SOURCE),
        decisionWaiting($world, null, 'The connection is ready.', 'system'),
    ];

    foreach ($refused as $row) {
        $this->actingAs($world->sam)->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $row->id, 'reason' => 'They clash.'])
            ->assertStatus(409)->assertJson(['error' => 'not_holdable', 'message' => 'This request cannot be held for a decision.']);
    }

    $this->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $held->id + 1000, 'reason' => 'They clash.'])->assertStatus(409)->assertJson(['error' => 'not_holdable']);
    $canRaise = array_column(ThreadQueuedMessagesData::for(decisionThreadOf($world), $world->sam), 'canRaise', 'id');

    expect($canRaise[$held->id])->toBeTrue()
        ->and(array_values(array_intersect_key($canRaise, array_flip(array_map(fn ($row) => $row->id, $refused)))))->not->toContain(true)
        ->and(ThreadDecision::query()->count())->toBe(0)
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBeNull();
});

it('refuses a reason that is missing, too short or too long, and a missing request id', function (array $input, string $field) {
    [$world, , $row] = decisionClash();

    $this->actingAs($world->sam)->postJson(route('threads.decisions.store', $world->thread), ['request_id' => $row->id, 'reason' => 'They clash.', ...$input])->assertStatus(422)->assertJsonValidationErrors($field);

    expect(ThreadDecision::query()->count())->toBe(0);
})->with([
    'no reason' => [['reason' => null], 'reason'],
    'a reason that is not text' => [['reason' => ['They', 'clash', 'here']], 'reason'],
    'two characters' => [['reason' => 'ab'], 'reason'],
    '301 characters' => [['reason' => str_repeat('a', 301)], 'reason'],
    'an empty request' => [['request_id' => null], 'request_id'],
    'a request that is not a number' => [['request_id' => 'first'], 'request_id'],
]);

it('refuses a body without a request or a reason', function () {
    [$world] = decisionClash();

    $this->actingAs($world->sam)->postJson(route('threads.decisions.store', $world->thread), [])->assertStatus(422)->assertJsonValidationErrors(['request_id', 'reason']);
});

it('refuses when nobody else asked for anything', function (bool $shared) {
    $world = decisionFixture($shared ? [] : ['shared_work_started_at' => null]);
    decisionTurn($world, $world->jonas, 'Group the board by owner');
    $row = decisionWaiting($world, $world->jonas, 'Group the board by stage');
    if (! $shared) {
        decisionTurn($world, $world->priya, 'Colour the stages');
    }

    expect(fn () => app(ThreadDecisions::class)->raiseByHand($world->thread, $world->jonas, $row->id, 'They clash.'))
        ->toThrow(fn (ThreadActionRefused $refused) => expect([$refused->errorCode, $refused->status, $refused->getMessage()])->toBe(['no_counterpart', 409, 'There is no request from someone else to weigh this against.']));
    expect(ThreadDecision::query()->count())->toBe(0)
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBeNull();
})->with(['only their own work' => true, 'a thread that one person works in' => false]);

it('keeps the held request while the decision is open, whatever else happens', function () {
    [$world, $decision, $held] = decisionHeld();
    $sentence = 'This request waits for a decision. Answer the decision first.';
    $thread = $world->thread;
    $update = route('threads.queued-messages.update', [$thread, $held->id]);

    $this->actingAs($world->sam)->postJson(route('threads.decisions.store', $thread), ['request_id' => $held->id, 'reason' => 'They clash.'])
        ->assertStatus(409)->assertJson(['error' => 'decision_open', 'message' => 'A decision is already open. Answer it first.']);
    $this->actingAs($world->jonas)->post(route('threads.queue.resume', $thread))->assertSessionHas('error', $sentence);
    $this->delete(route('threads.queued-messages.destroy', [$thread, $held->id]))->assertSessionHas('error', $sentence);
    $this->patch($update, ['mode' => 'steer'])->assertSessionHas('error', $sentence);
    $this->patch($update, ['text' => 'Delete the whole board'])->assertSessionHas('error', $sentence);

    foreach ([fn () => app(ThreadQueue::class)->resume(decisionThreadOf($world), $world->jonas), fn () => app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $held->id, $world->jonas)] as $call) {
        expect($call)->toThrow(fn (ThreadActionRefused $refused) => expect([$refused->errorCode, $refused->status])->toBe(['decision_waits', 409]));
    }

    $running = decisionTurn($world, $world->priya, 'Colour the stages', TurnState::Running);
    $this->actingAs($world->jonas)->post(route('threads.messages.store', $thread), ['message' => 'Also colour the stages', 'send_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
    $typed = PendingSteeringMessage::queuedRequestsFor($thread)->where('text', 'Also colour the stages')->sole();
    $typed->delete();
    $this->actingAs($world->sam)->post(route('threads.stop', $thread))->assertRedirect();
    $running->refresh()->forceFill(['turn_state' => TurnState::Completed])->save();
    app(QueuedMessageRunner::class)->afterTurn($running);
    DB::transaction(fn () => app(ThreadQueue::class)->clearWhenNothingWaits(decisionThreadOf($world)));

    expect(decisionRunsAfter($world, $running))->toBe([])
        ->and($held->refresh()->text)->toBe('Group the board by owner')
        ->and($held->mode)->toBe(SteeringMode::Queue)
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and($decision->refresh()->state->value)->toBe('open')
        ->and(ThreadDecision::query()->count())->toBe(1);

    // Also when nothing waits any more.
    PendingSteeringMessage::query()->delete();
    DB::transaction(fn () => app(ThreadQueue::class)->clearWhenNothingWaits(decisionThreadOf($world)));

    expect(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Decision);
});

it('refuses the phone app to remove, switch or edit the held request', function () {
    require_once __DIR__ . '/../../../Support/AppApiHelpers.php';
    [$world, , $held] = decisionHeld();
    $path = appThreadPath($world->thread, "/queued-messages/{$held->refresh()->uuid}");
    $headers = phoneHeadersFor($world->jonas);

    $this->deleteJson($path, [], $headers)->assertStatus(409)->assertJson(['error' => 'decision_waits', 'message' => 'This request waits for a decision. Answer the decision first.']);
    $this->patchJson($path, ['mode' => 'steer'], $headers)->assertStatus(409)->assertJson(['error' => 'decision_waits']);
    $this->patchJson($path, ['text' => 'Delete the whole board'], $headers)->assertStatus(409)->assertJson(['error' => 'decision_waits']);

    expect($held->refresh()->text)->toBe('Group the board by owner')
        ->and($held->mode)->toBe(SteeringMode::Queue);
});

it('labels the paused queue and locks the held row', function () {
    [$world, , $held] = decisionHeld();
    $thread = decisionThreadOf($world);
    $queued = ThreadQueuedMessagesData::for($thread, $world->jonas);
    $pause = ThreadQueueData::for($thread, $world->jonas, $queued)['pause'];

    expect([$pause['reason'], $pause['label'], $pause['canResume'], $pause['by']['firstName']])->toBe(['decision', 'Paused: waiting for a decision', false, 'Sam'])
        ->and($queued[0])->toMatchArray(['id' => $held->id, 'canEditText' => false, 'canSwitch' => false, 'canRemove' => false, 'canRaise' => false]);
});

it('leaves the clash in charge of the queue when Yak offers a choice beside it', function () {
    [$world, $decision, $held] = decisionHeld();
    foreach (['list.html', 'cards.html'] as $name) {
        decisionFile($world, null, $name);
    }

    app(ChoiceOffers::class)->offer(decisionThreadOf($world), ['question' => 'Which board?', 'first' => ['title' => 'List', 'path' => 'list.html'], 'second' => ['title' => 'Cards', 'path' => 'cards.html']]);

    $thread = decisionThreadOf($world);

    expect(ThreadDecisions::openFor($thread)?->id)->toBe($decision->id)
        ->and(ClearCommand::isBlockedByDecision($thread))->toBeTrue()
        ->and(app(ThreadDecisions::class)->holds($held, $thread))->toBeTrue();
});

it('holds only the request of the open decision', function () {
    [$world, $decision, $held] = decisionHeld();
    $other = decisionWaiting($world, $world->jonas, 'Add a footer');
    $decisions = app(ThreadDecisions::class);
    $thread = decisionThreadOf($world);

    expect($decisions->holds($other, $thread))->toBeFalse()
        ->and($decisions->holds($held, $thread))->toBeTrue();

    $decision->forceFill(['state' => 'settled'])->save();

    expect($decisions->holds($held, $thread))->toBeFalse()
        ->and(ThreadDecisions::openFor($thread))->toBeNull();
});

it('raises the decision also when the push fails', function () {
    [$world, , $row] = decisionClash();
    $this->mock(ThreadPush::class)->shouldReceive('send')->andThrow(new RuntimeException('no push'));

    app(ThreadDecisions::class)->raiseByHand($world->thread, $world->sam, $row->id, 'They clash.');

    expect(ThreadDecision::query()->count())->toBe(1);
});
