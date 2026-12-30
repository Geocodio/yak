<?php

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\QueuePauseReason;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadRecapData;
use App\Http\Resources\ThreadRunLogData;
use App\Http\Resources\ThreadSharedFilesData;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Services\Plans\ChoiceOffers;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/DecisionFixtures.php';

/**
 * Priya's finished turn wrote `board.html` and Claude held Jonas's request.
 *
 * @return array{0: stdClass, 1: ThreadDecision, 2: Artifact}
 */
function decisionSharedFileWorld(): array
{
    $world = decisionFixture();
    $first = decisionTurn($world, $world->priya, 'Group the board by stage');
    $file = decisionFile($world, $first, 'board.html');
    $running = decisionTurn($world, $world->jonas, 'Group the board by owner', TurnState::Running);
    $decision = app(ThreadDecisions::class)->raiseFromClaude($world->thread, $running, 'Both change the board.');
    $running->forceFill(['turn_state' => TurnState::Completed])->save();

    return [$world, $decision, $file];
}

it('raises on the shared file the earlier turn wrote and builds both while the queue stays paused', function () {
    [$world, $decision, $file] = decisionSharedFileWorld();
    $later = decisionWaiting($world, $world->priya, 'Add a footer');
    $before = decisionLastRunId($world);
    $pushes = decisionPushes();

    expect([$decision->output_kind, $decision->artifact_id, $decision->artifact_version])->toBe(['shared_file', $file->id, 1]);

    $payload = $this->actingAs($world->sam)->postJson(route('threads.decisions.choose', [$world->thread, $decision]), ['choice' => 'both'])->assertOk()->json('decision');
    $started = decisionRunsAfter($world, $before);

    expect([$payload['state'], $payload['choice']])->toBe(['variants', 'both'])
        ->and($payload['file']['fileName'])->toBe('board.html')
        ->and($payload['variants'])->toBe(['a' => 'board.variant-a.html', 'b' => 'board.variant-b.html'])
        ->and($started)->toHaveCount(1)
        ->and(TurnRequester::userIdOf($started[0]))->toBe($world->jonas->id)
        ->and($started[0]->prompt)->toContain('The team chose to build both. Leave board.html as it is and write two new shared files: board.variant-a.html')
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Decision)
        ->and(PendingSteeringMessage::queuedRequestsFor($world->thread)->pluck('id')->all())->toBe([$later->id])
        ->and($pushes->getArrayCopy())->toBe([])
        ->and(ThreadDecisions::openFor(decisionThreadOf($world))?->id)->toBe($decision->id)
        ->and(decisionPagesAreCurrent($world))->toBeTrue();

    $started[0]->forceFill(['turn_state' => TurnState::Completed])->save();
    app(QueuedMessageRunner::class)->afterTurn($started[0]);

    expect(decisionRunsAfter($world, $started[0]))->toBe([])
        ->and($decision->refresh()->state->value)->toBe('variants');
});

it('waits for a running turn and then starts the build exactly once', function () {
    [$world, $decision] = decisionSharedFileWorld();
    $running = decisionTurn($world, $world->priya, 'Add a footer', TurnState::Running);

    app(ThreadDecisions::class)->choose(decisionThreadOf($world), $decision, $world->sam, DecisionChoice::Both);

    expect(decisionRunsAfter($world, $running))->toBe([]);

    $running->forceFill(['turn_state' => TurnState::Completed])->save();
    app(QueuedMessageRunner::class)->afterTurn($running);
    app(QueuedMessageRunner::class)->afterTurn($running);

    expect(decisionRunsAfter($world, $running))->toHaveCount(1)
        ->and(decisionRunsAfter($world, $running)[0]->prompt)->toContain('The team chose to build both');
});

it('settles Build both without variants when the held request left the thread', function () {
    [$world, $decision] = decisionSharedFileWorld();
    PendingSteeringMessage::query()->delete();

    $this->actingAs($world->sam)->postJson(route('threads.decisions.choose', [$world->thread, $decision]), ['choice' => 'both'])->assertOk()->assertJsonPath('decision.state', 'settled');

    expect(decisionThreadOf($world)->queue_paused_reason)->toBeNull();
});

it('names a preference, takes it back and never counts it', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $world = decisionFixture();
    $decision = decisionVariantsOf($world);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $prefer = route('threads.decisions.prefer', [$world->thread, $decision]);
    $named = fn (User $person, ?string $variant): array => array_map(
        fn (array $entry): array => [$entry['person']['firstName'], $entry['variant']],
        $this->actingAs($person)->putJson($prefer, ['variant' => $variant])->assertOk()->json('decision.preferences'),
    );

    expect($named($world->priya, 'b'))->toBe([['Priya', 'b']])
        ->and($named($elena, 'a'))->toBe([['Priya', 'b'], ['Elena', 'a']])
        ->and($named($world->priya, 'a'))->toBe([['Priya', 'a'], ['Elena', 'a']])
        ->and($named($world->priya, null))->toBe([['Elena', 'a']])
        ->and($named($elena, null))->toBe([])
        ->and($decision->refresh()->preferences)->toBeNull()
        ->and(ThreadParticipant::query()->where('thread_id', $world->thread->id)->where('user_id', $elena->id)->exists())->toBeTrue()
        ->and(ThreadEvent::query()->where('thread_id', $world->thread->id)->where('type', 'decision')->latest('sequence')->first()->payload['preferences'])->toBe([]);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type === 'decision');

    $this->putJson($prefer, ['variant' => 'c'])->assertStatus(422)->assertJsonValidationErrors('variant');
    $this->putJson($prefer, [])->assertStatus(422)->assertJsonValidationErrors('variant');
});

it('settles with a picked variant and asks Claude once under the name of the picker', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $pushes = decisionPushes();
    $world = decisionFixture();
    $decision = decisionVariantsOf($world);
    $before = decisionLastRunId($world);

    $payload = $this->actingAs($world->sam)->postJson(route('threads.decisions.pick', [$world->thread, $decision]), ['pick' => 'b', 'text' => 'ignored'])->assertOk()->json('decision');
    $started = decisionRunsAfter($world, $before);

    expect([$payload['state'], $payload['pick'], $payload['mixText'], $payload['pickedBy']['firstName']])->toBe(['settled', 'b', null, 'Sam'])
        ->and($started)->toHaveCount(1)
        ->and(TurnRequester::userIdOf($started[0]))->toBe($world->sam->id)
        ->and($started[0]->prompt)->toContain('The team picked variant B. Copy board.variant-b.html over board.html exactly as it is.')
        ->and($started[0]->prompt)->toContain("[Yak: request from Sam Example]\n\nUse variant B for board.html")
        ->and($decision->refresh()->picked_at->diffInSeconds(now(), true))->toBeLessThan(5.0)
        ->and(ThreadParticipant::query()->where('thread_id', $world->thread->id)->where('user_id', $world->sam->id)->exists())->toBeTrue()
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBeNull()
        ->and($pushes->getArrayCopy())->toBe([[['Jonas Lund', 'Priya Nair'], 'Sam picked variant B', "decision-{$decision->id}"]])
        ->and(decisionPagesAreCurrent($world))->toBeTrue();
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type === 'decision');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $sent): bool => $sent->type !== 'decision');

    $this->postJson(route('threads.decisions.pick', [$world->thread, $decision]), ['pick' => 'a'])->assertStatus(409)->assertJson(['error' => 'decision_answered', 'message' => 'Someone answered this decision already.']);
    $this->putJson(route('threads.decisions.prefer', [$world->thread, $decision]), ['variant' => 'b'])->assertStatus(409)->assertJson(['error' => 'decision_answered']);

    expect(decisionRunsAfter($world, $before))->toHaveCount(1);
});

it('carries the typed text of a mix as the request, also when a variant was never written', function () {
    $pushes = decisionPushes();
    $world = decisionFixture();
    $decision = decisionVariantsOf($world, ['board.variant-a.html']);
    $pick = route('threads.decisions.pick', [$world->thread, $decision]);
    $before = decisionLastRunId($world);

    $this->actingAs($world->sam)->postJson($pick, ['pick' => 'b'])->assertStatus(409)->assertJson(['error' => 'variant_missing', 'message' => 'That variant is not ready yet.']);
    $this->postJson($pick, ['pick' => 'mix'])->assertStatus(422)->assertJsonValidationErrors('text');
    $this->postJson($pick, ['pick' => 'mix', 'text' => str_repeat('a', 2001)])->assertStatus(422)->assertJsonValidationErrors('text');
    $this->postJson($pick, ['pick' => 'c'])->assertStatus(422)->assertJsonValidationErrors('pick');
    $this->postJson($pick, [])->assertStatus(422)->assertJsonValidationErrors('pick');
    $this->postJson($pick, ['pick' => 'mix', 'text' => ['A', 'B']])->assertStatus(422)->assertJsonValidationErrors('text');

    expect($decision->refresh()->state->value)->toBe('variants')
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Decision);

    $payload = $this->postJson($pick, ['pick' => 'mix', 'text' => '  B, plus the order from A  '])->assertOk()->json('decision');
    $prompt = decisionRunsAfter($world, $before)[0]->prompt;

    expect([$payload['pick'], $payload['mixText']])->toBe(['mix', 'B, plus the order from A'])
        ->and($prompt)->toContain('The team asked for a mix of board.variant-a.html and board.variant-b.html. Write the result to board.html')
        ->and($prompt)->toContain("[Yak: request from Sam Example]\n\nB, plus the order from A")
        ->and($pushes[0][1])->toBe('Sam asked for a mix of the two variants');
});

it('queues the pick ahead of what waits and joins the picker to the thread while a turn runs', function () {
    $world = decisionFixture();
    $decision = decisionVariantsOf($world);
    $waiting = decisionWaiting($world, $world->priya, 'Add a footer');
    decisionTurn($world, $world->priya, 'Colour the stages', TurnState::Running);

    app(ThreadDecisions::class)->pick(decisionThreadOf($world), $decision, $world->sam, DecisionPick::A, null);
    $queued = PendingSteeringMessage::queuedRequestsFor($world->thread)->get();

    expect($queued->pluck('text')->all())->toBe(['Use variant A for board.html', 'Add a footer'])
        ->and($queued[1]->id)->toBe($waiting->id)
        ->and(ThreadParticipant::query()->where('thread_id', $world->thread->id)->where('user_id', $world->sam->id)->exists())->toBeTrue();
});

it('refuses a preference or a pick before the build', function () {
    [$world, $decision] = decisionSharedFileWorld();

    $this->actingAs($world->sam)->putJson(route('threads.decisions.prefer', [$world->thread, $decision]), ['variant' => 'a'])->assertStatus(409)->assertJson(['error' => 'decision_answered']);
    $this->postJson(route('threads.decisions.pick', [$world->thread, $decision]), ['pick' => 'a'])->assertStatus(409)->assertJson(['error' => 'decision_answered']);

    expect($decision->refresh()->preferences)->toBeNull()
        ->and($decision->state->value)->toBe('open');
});

it('lets one person pick a page of a choice that Yak offered, without touching the queue', function () {
    $pushes = decisionPushes();
    $world = decisionFixture();
    decisionTurn($world, $world->priya, 'Make a board', TurnState::Running);
    foreach (['list.html', 'cards.html'] as $name) {
        decisionFile($world, null, $name);
    }
    app(ChoiceOffers::class)->offer(decisionThreadOf($world), ['question' => 'Which board?', 'first' => ['title' => 'List', 'path' => 'list.html'], 'second' => ['title' => 'Cards', 'path' => 'cards.html']]);
    $decision = ThreadDecision::query()->sole();
    $recap = fn (): array => collect(ThreadRecapData::for(decisionThreadOf($world), $world->sam, ThreadRunLogData::runs(decisionThreadOf($world)))['items'])->where('kind', 'decision')->pluck('text')->all();
    expect($recap())->toContain('is waiting for a pick: A, List, or B, Cards.');
    $world->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();

    app(ThreadDecisions::class)->pick(decisionThreadOf($world), $decision, $world->jonas, DecisionPick::B, null);
    $request = PendingSteeringMessage::query()->sole();

    expect($request->text)->toBe('Use Cards.')
        ->and($request->decision)->toMatchArray(['role' => 'pick', 'kind' => 'choice', 'variantB' => 'cards.html', 'titles' => ['a' => 'List', 'b' => 'Cards']])
        ->and(decisionThreadOf($world)->queue_paused_reason)->toBe(QueuePauseReason::Stopped)
        ->and($pushes[count($pushes) - 1][1])->toBe('Jonas picked Cards')
        ->and($recap())->toBe(['picked Cards.']);
});

/**
 * A turn whose request carried the decision's card, and the file it saved.
 */
function decisionCardRun(stdClass $world, ThreadDecision $decision, User $author, string $role, string $file): TaskRun
{
    $card = ['id' => $decision->id, 'role' => $role, 'choice' => 'both', 'pick' => null, 'decidedBy' => 'Sam Example', 'firstName' => 'Priya Nair', 'firstUserId' => $world->priya->id, 'firstText' => 'x', 'secondName' => 'Jonas Lund', 'secondUserId' => $world->jonas->id, 'fileName' => 'board.html', 'variantA' => null, 'variantB' => null];
    $run = decisionTurn($world, $author, 'Build it', message: ['decision' => $card]);
    decisionFile($world, $run, $file);
    // The page names people only for a run that started after the work became shared and that has its start event.
    $run->forceFill(['started_at' => now()])->save();
    ThreadEvent::factory()->create(['thread_id' => $world->thread->id, 'type' => 'turn', 'sequence' => $run->id, 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

it('names both requesters on the files a decision built, and the picker too', function () {
    $world = decisionFixture();
    $decision = ThreadDecision::factory()->variants()->create(['thread_id' => $world->thread->id]);
    decisionCardRun($world, $decision, $world->jonas, 'both', 'board.variant-a.html');
    $pick = decisionCardRun($world, $decision, $world->sam, 'pick', 'board.html');
    decisionCardRun($world, $decision, $world->sam, 'request', 'other.html');
    app(ThreadParticipants::class)->record($world->thread, $world->sam);
    $list = function () use ($world): array {
        $thread = decisionThreadOf($world);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $files = collect(ThreadSharedFilesData::for($thread))->keyBy('name')->map(fn (array $file): array => array_column($file['askedBy'], 'name'));
        DB::disableQueryLog();

        return [$files->all(), count(DB::getQueryLog())];
    };
    [$files, $queries] = $list();

    expect($files['board.variant-a.html'])->toBe(['Jonas Lund', 'Priya Nair'])
        ->and($files['board.html'])->toBe(['Sam Example', 'Priya Nair', 'Jonas Lund'])
        ->and($files['other.html'])->toBe(['Sam Example']);

    foreach (range(1, 3) as $round) {
        decisionCardRun($world, $decision, $world->sam, 'mix', "board.variant-a{$round}.html");
    }
    [$more, $moreQueries] = $list();

    expect($more)->toHaveCount(6)
        ->and($moreQueries)->toBe($queries);
});
