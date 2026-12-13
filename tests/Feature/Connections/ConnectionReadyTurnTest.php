<?php

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAuth;
use App\Enums\QueuePauseReason;
use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Laravel\Mcp\Client\OAuth\TokenSet;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(function () {
    [$this->thread, $this->priya, $this->jonas] = recapWorld();
    app(ThreadParticipants::class)->record($this->thread, $this->jonas);
    $this->connection = Connection::factory()->sensitive()->create(['name' => 'Metabase', 'slug' => 'metabase']);
    $this->turnCount = fn (): int => TaskRun::query()->where('thread_id', $this->thread->id)->count();
    $this->card = fn (string $kind = 'sensitive', ?User $for = null): ThreadConnectionRequest => ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => ($for ?? $this->priya)->id, 'kind' => $kind, 'state' => 'open']);
    $this->answer = fn (ThreadConnectionRequest $card, User $person, bool $allow = true) => $this->actingAs($person)->post(route('threads.connection-requests.decide', [$this->thread, $card]), ['allow' => $allow])->assertRedirect();
});

it('goes on with a new turn of Yaks own text in the name of the person whose request asked, not of the one who pressed', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Read the report'), 'I need the connection.');
    $card = ($this->card)('sensitive', $this->jonas);
    $steps = [['title' => 'Read the report', 'state' => 'active']];
    $this->thread->forceFill(['steps' => $steps])->save();
    $before = ($this->turnCount)();

    ($this->answer)($card, $this->priya);

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    $messages = ThreadTurnMessage::query()->where('task_run_id', $turn->id)->orderBy('id')->get();
    expect(($this->turnCount)())->toBe($before + 1)
        ->and($turn->driver_user_id)->toBe($this->jonas->id)
        ->and($turn->prompt)->toContain('The connection Metabase is ready. Go on with the work.')
        ->and($messages->where('kind', TurnMessageKind::Steer)->pluck('source')->all())->toBe(['stack'])
        ->and(TurnRequester::stackLineOf($messages))->toBe('A connection is ready')
        ->and($this->thread->fresh()->steps)->toBe($steps)
        ->and(TurnRequester::personsRequest($turn))->toBeNull();
});

it('starts nothing at once when the answer is no, and keeps the text waiting when the thread is paused or has a waiting message', function (string $case, ?string $source) {
    $card = ($this->card)();

    if ($case !== 'declined') {
        $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    }

    if (str_ends_with($case, 'waits')) {
        app(ThreadTurns::class)->steer($this->thread, 'Then the header', $case === 'own waits' ? $this->priya : $this->jonas, null, source: 'thread', isQueueOnly: true);
    }

    $before = ($this->turnCount)();
    $waiting = PendingSteeringMessage::query()->count();

    ($this->answer)($card, $this->priya, $case !== 'declined');

    expect(($this->turnCount)())->toBe($before)
        ->and(PendingSteeringMessage::query()->count())->toBe($waiting + ($source === null ? 0 : 1))
        ->and(PendingSteeringMessage::query()->latest('id')->first()?->source)->toBe($source);

    if ($source === 'system') {
        expect(PendingSteeringMessage::query()->latest('id')->first()->text)->toBe('The connection Metabase is ready.');
    }
})->with([
    'declined' => ['declined', null],
    'paused' => ['paused', 'stack'],
    'a message of the same person waits' => ['own waits', 'system'],
    'a message of another person waits' => ['waits', 'stack'],
]);

it('reaches the running turn of the same person, and waits behind the turn of another', function (bool $isSamePerson) {
    $card = ($this->card)();
    startRecapTurn($this->thread, recapAsk($this->thread, $isSamePerson ? $this->priya : $this->jonas, 'Explain the board'));
    $before = ($this->turnCount)();

    ($this->answer)($card, $this->priya);

    expect(($this->turnCount)())->toBe($before)
        ->and(PendingSteeringMessage::query()->where('source', 'stack')->sole()->mode)->toBe($isSamePerson ? SteeringMode::Steer : SteeringMode::Queue);
})->with(['the same person' => true, 'another person' => false]);

it('plays it to the end: the person answers twice while a turn of somebody else runs, and one turn follows in their name', function () {
    $card = ($this->card)();
    $running = startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Explain the board'));
    $before = ($this->turnCount)();

    ($this->answer)($card, $this->priya);
    ($this->answer)($card, $this->priya);
    expect(($this->turnCount)())->toBe($before);

    finishRecapTurn($this->thread, $running, 'Explained it.');

    $next = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect(($this->turnCount)())->toBe($before + 1)
        ->and($next->driver_user_id)->toBe($this->priya->id)
        ->and($next->prompt)->toContain('The connection Metabase is ready. Go on with the work.');
});

it('runs in nobody\'s name when the person of the card lost access or the card has no person', function (string $case) {
    $card = ($this->card)('sensitive', $this->jonas);

    if ($case === 'no connection') {
        $this->connection->update(['access' => ConnectionAccess::Chosen]);
        $this->connection->users()->attach($this->priya->id);
    } else {
        $card->forceFill(['user_id' => null])->save();
    }

    ($this->answer)($card, $this->priya);

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($turn->prompt)->toContain('The connection Metabase is ready.')->and($turn->driver_user_id)->toBeNull();
})->with(['no connection', 'no person']);

it('asks again whose name the waiting text carries when its turn starts', function (bool $doesSomebodyElseWrite) {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Read the report'), 'I need the connection.');
    $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();

    ($this->answer)(($this->card)('sensitive', $this->jonas), $this->priya);
    expect(PendingSteeringMessage::query()->where('source', 'stack')->sole()->author_user_id)->toBe($this->jonas->id);

    if ($doesSomebodyElseWrite) {
        finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Delete the old rows'), 'Done.');
    }

    $this->thread->refresh()->forceFill(['queue_paused_reason' => null])->save();
    $turn = app(QueuedMessageRunner::class)->startNext($this->thread);

    expect($turn->prompt)->toContain('The connection Metabase is ready.')
        ->and($turn->driver_user_id)->toBe($doesSomebodyElseWrite ? null : $this->jonas->id)
        ->and(app(ActiveRequester::class)->for($this->thread->refresh())?->id)->toBe($doesSomebodyElseWrite ? null : $this->jonas->id);
})->with(['nobody else wrote' => false, 'somebody else wrote' => true]);

it('waits in nobody\'s name behind the running turn of somebody else', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Read the report'), 'I need the connection.');
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Delete the old rows'));

    ($this->answer)(($this->card)('sensitive', $this->jonas), $this->priya);

    expect(PendingSteeringMessage::query()->where('source', 'stack')->sole())->author_user_id->toBeNull()->mode->toBe(SteeringMode::Queue);
});

it('runs in nobody\'s name after a finished turn of somebody else', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Read the report'), 'I need the connection.');
    $card = ($this->card)('sensitive', $this->jonas);
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Delete the old rows'), 'Done.');

    ($this->answer)($card, $this->priya);

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($turn->prompt)->toContain('The connection Metabase is ready.')->and($turn->driver_user_id)->toBeNull();
});

it('keeps the name of the person who asked and signs in, also after a turn of somebody else', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Explain the board'), 'Done.');

    ($this->answer)(($this->card)(), $this->priya);

    expect(TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->driver_user_id)->toBe($this->priya->id);
});

it('does not go on with the request of another person when somebody signs in with their own account', function () {
    resolveHostsPublicly();
    $connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase-oauth']);
    $card = ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->jonas->id, 'kind' => 'sign_in', 'state' => 'open']);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', time() + 3600, clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => '/threads/' . $this->thread->public_id]);
    app()->instance(ConnectionOAuth::class, $oauth);
    fakeMcpServer();
    $before = ($this->turnCount)();

    $this->actingAs($this->priya)->withSession(['connections.sign-in' => ['connection' => $connection->id, 'user' => $this->priya->id]])->get(route('connections.callback'))->assertRedirect();

    expect($card->fresh()->state)->toBe('open')->and(($this->turnCount)())->toBe($before);
});

it('starts one turn when the card is answered twice', function () {
    $card = ($this->card)();
    $before = ($this->turnCount)();

    ($this->answer)($card, $this->priya);
    TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->forceFill(['turn_state' => 'completed'])->save();
    ($this->answer)($card, $this->priya);

    expect(($this->turnCount)())->toBe($before + 1);
});

it('goes on after a sign-in for the person who signed in', function () {
    resolveHostsPublicly();
    $connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase-oauth']);
    $card = ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id, 'kind' => 'sign_in', 'state' => 'open']);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', time() + 3600, clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => '/threads/' . $this->thread->public_id]);
    app()->instance(ConnectionOAuth::class, $oauth);
    fakeMcpServer();
    $before = ($this->turnCount)();

    $this->actingAs($this->priya)->withSession(['connections.sign-in' => ['connection' => $connection->id, 'user' => $this->priya->id]])->get(route('connections.callback'))->assertRedirect();

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($card->fresh()->state)->toBe('done')->and(($this->turnCount)())->toBe($before + 1)
        ->and($turn->driver_user_id)->toBe($this->priya->id)->and($turn->prompt)->toContain('The connection Metabase is ready.');
});

it('starts nothing when another sign-in closed the card at the same moment', function () {
    resolveHostsPublicly();
    $connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase-oauth']);
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id, 'kind' => 'sign_in', 'state' => 'open']);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', time() + 3600, clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => null]);
    app()->instance(ConnectionOAuth::class, $oauth);
    fakeMcpServer();
    $before = ($this->turnCount)();
    ThreadConnectionRequest::retrieved(fn (ThreadConnectionRequest $card) => ThreadConnectionRequest::query()->whereKey($card->id)->update(['state' => 'done']));

    $this->actingAs($this->priya)->withSession(['connections.sign-in' => ['connection' => $connection->id, 'user' => $this->priya->id]])->get(route('connections.callback'))->assertRedirect();

    expect(($this->turnCount)())->toBe($before);
});

it('goes on with the request of another person when an admin signs in to the shared account', function () {
    resolveHostsPublicly();
    $admin = User::factory()->admin()->create();
    $connection = Connection::factory()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase-shared']);
    $card = ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id, 'kind' => 'sign_in', 'state' => 'open']);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', time() + 3600, clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => null]);
    app()->instance(ConnectionOAuth::class, $oauth);
    fakeMcpServer();
    $before = ($this->turnCount)();

    $this->actingAs($admin)->withSession(['connections.sign-in' => ['connection' => $connection->id, 'user' => $admin->id]])->get(route('connections.callback'))->assertRedirect();

    expect($card->fresh()->state)->toBe('done')->and(($this->turnCount)())->toBe($before + 1)
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->driver_user_id)->toBe($this->priya->id);
});
