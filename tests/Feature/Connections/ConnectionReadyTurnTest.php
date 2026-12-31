<?php

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAuth;
use App\Enums\QueuePauseReason;
use App\Enums\RepositoryPermission;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Laravel\Mcp\Client\OAuth\TokenSet;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$this->thread, $task] = threadWithTask();
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $this->thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $this->priya->id, 'owner_user_id' => $this->priya->id])->save();
    app(ThreadParticipants::class)->record($this->thread, $this->jonas);
    $this->connection = Connection::factory()->sensitive()->create(['name' => 'Metabase', 'slug' => 'metabase']);

    // A turn that a person asked for, stored as the product leaves it.
    $this->turnOf = function (User $person, TurnState $state = TurnState::Completed) use ($task): TaskRun {
        $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $task->id, 'turn_state' => $state]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $person->id, 'author_name' => $person->name, 'source' => 'thread', 'text' => 'Read the report']);

        // A turn runs in a sandbox with a live runner, which is what a message can reach.
        if ($state === TurnState::Running) {
            $this->thread->forceFill(['runner_generation' => 1, 'runner_holds_generation' => 1, 'runner_state' => RunnerState::Busy, 'lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => 'turn-1'])->save();
        }

        return $run;
    };
    $this->card = fn (?User $for, array $attributes = []): ThreadConnectionRequest => ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $for?->id, 'kind' => 'sensitive', ...$attributes]);
    $this->answer = fn (ThreadConnectionRequest $card, User $person, bool $allow = true) => $this->actingAs($person)->post(route('threads.connection-requests.decide', [$this->thread, $card]), ['allow' => $allow])->assertRedirect();
    $this->turnCount = fn (): int => TaskRun::query()->where('thread_id', $this->thread->id)->count();
    $this->latestTurn = fn (): TaskRun => TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->firstOrFail();
    // GitHub lets only these people open the repository of the thread.
    $this->repositoryOpensFor = function (User ...$people): void {
        askGitHubWhoOpensRepositories();
        letOpen(Repository::factory()->create(['slug' => $this->thread->repo]), RepositoryPermission::Write, ...$people);
    };
    $this->waiting = fn (): PendingSteeringMessage => PendingSteeringMessage::query()->where('source', 'stack')->sole();
});

it('goes on with a turn of Yaks own text in the name of the person who asked, not of the one who pressed, once', function () {
    ($this->turnOf)($this->jonas);
    $card = ($this->card)($this->jonas);
    $steps = [['title' => 'Read the report', 'state' => 'active']];
    $this->thread->forceFill(['steps' => $steps])->save();

    ($this->answer)($card, $this->priya);
    $turn = ($this->latestTurn)();
    $turn->forceFill(['turn_state' => TurnState::Completed])->save();
    ($this->answer)($card, $this->priya);

    $messages = ThreadTurnMessage::query()->where('task_run_id', $turn->id)->orderBy('id')->get();
    expect(($this->turnCount)())->toBe(2)
        ->and($turn->driver_user_id)->toBe($this->jonas->id)
        ->and($turn->prompt)->toContain('The connection Metabase is ready. Go on with the work.')
        ->and($messages->where('kind', TurnMessageKind::Steer)->pluck('source')->all())->toBe(['stack'])
        ->and(TurnRequester::stackLineOf($messages))->toBe('A connection is ready')
        ->and($this->thread->fresh()->steps)->toBe($steps)
        ->and(TurnRequester::personsRequest($turn))->toBeNull();
});

it('starts nothing when the answer is no, and keeps the news waiting on a paused thread or behind a waiting message', function (string $case, ?string $source, ?string $text) {
    if ($case !== 'declined') {
        $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    }

    if (str_ends_with($case, 'waits')) {
        app(ThreadTurns::class)->steer($this->thread, 'Then the header', $case === 'own message waits' ? $this->priya : $this->jonas, null, source: 'thread', isQueueOnly: true);
    }

    $waiting = PendingSteeringMessage::query()->count();

    ($this->answer)(($this->card)($this->priya), $this->priya, $case !== 'declined');

    $latest = PendingSteeringMessage::query()->latest('id')->first();
    expect(($this->turnCount)())->toBe(0)
        ->and(PendingSteeringMessage::query()->count())->toBe($waiting + ($source === null ? 0 : 1))
        ->and($latest?->source)->toBe($source);

    if ($text !== null) {
        expect($latest->text)->toBe($text);
    }
})->with([
    'declined' => ['declined', null, null],
    'paused' => ['paused', 'stack', null],
    'a message of the same person waits' => ['own message waits', 'system', 'The connection Metabase is ready.'],
    'a message of another person waits' => ['another message waits', 'stack', null],
]);

it('reaches the running turn of the same person and waits in nobody\'s name behind the turn of another', function (string $runs, string $asks, SteeringMode $mode, ?string $author) {
    ($this->turnOf)($this->jonas);
    ($this->turnOf)($this->{$runs}, TurnState::Running);
    $card = ($this->card)($this->{$asks});

    ($this->answer)($card, $this->priya);
    ($this->answer)($card, $this->priya);

    expect(($this->turnCount)())->toBe(2)
        ->and(($this->waiting)())->mode->toBe($mode)->author_user_id->toBe($author === null ? null : $this->{$author}->id);

    if ($mode === SteeringMode::Queue) {
        ($this->latestTurn)()->forceFill(['turn_state' => TurnState::Completed])->save();
        $this->thread->refresh()->forceFill(['runner_state' => RunnerState::Idle, 'lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
        app(QueuedMessageRunner::class)->startNext($this->thread);

        expect(($this->turnCount)())->toBe(3)
            ->and(($this->latestTurn)()->driver_user_id)->toBe($author === null ? null : $this->{$author}->id);
    }
})->with([
    'the same person' => ['priya', 'priya', SteeringMode::Steer, 'priya'],
    'the one who pressed, behind another' => ['jonas', 'priya', SteeringMode::Queue, 'priya'],
    'an asker who did not press, behind another' => ['priya', 'jonas', SteeringMode::Queue, null],
]);

it('runs in nobody\'s name when the card lends no account, and keeps the name of an asker who presses', function (string $case, bool $isPriya) {
    ($this->turnOf)($this->jonas);
    $card = ($this->card)($case === 'no person' ? null : ($isPriya ? $this->priya : $this->jonas));

    if ($case === 'no access') {
        $this->connection->update(['access' => ConnectionAccess::Chosen]);
        $this->connection->users()->attach($this->priya->id);
    }

    if ($case === 'no repository access') {
        ($this->repositoryOpensFor)($this->priya);
    }

    if ($case === 'somebody else wrote since') {
        ($this->turnOf)($this->priya);
    }

    ($this->answer)($card, $this->priya);

    expect(($this->latestTurn)())->prompt->toContain('The connection Metabase is ready.')
        ->driver_user_id->toBe($isPriya ? $this->priya->id : null);
})->with([
    'lost access' => ['no access', false],
    'a card without a person' => ['no person', false],
    'the asker cannot open the repository' => ['no repository access', false],
    'somebody else wrote since' => ['somebody else wrote since', false],
    'the asker presses after a turn of another' => ['asker presses', true],
]);

it('asks again whose name the waiting text carries when its turn starts', function (bool $doesSomebodyElseWrite) {
    ($this->turnOf)($this->jonas);
    $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();

    ($this->answer)(($this->card)($this->jonas), $this->priya);
    expect(($this->waiting)()->author_user_id)->toBe($this->jonas->id);

    if ($doesSomebodyElseWrite) {
        ($this->turnOf)($this->priya);
    }

    $this->thread->refresh()->forceFill(['queue_paused_reason' => null])->save();
    $turn = app(QueuedMessageRunner::class)->startNext($this->thread);
    $expected = $doesSomebodyElseWrite ? null : $this->jonas->id;

    expect($turn->prompt)->toContain('The connection Metabase is ready.')
        ->and($turn->driver_user_id)->toBe($expected)
        ->and(app(ActiveRequester::class)->for($this->thread->refresh())?->id)->toBe($expected);
})->with(['nobody else wrote' => false, 'somebody else wrote' => true]);

it('goes on after a sign-in only for the cards that the sign-in closes', function (string $account, string $signsIn, string $cardState, ?string $driver) {
    resolveHostsPublicly();
    $admin = User::factory()->admin()->create();
    ($this->turnOf)($this->priya);
    $this->connection = Connection::factory()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase-oauth', 'account_mode' => $account === 'shared' ? 'shared' : 'personal']);
    $card = ($this->card)($this->priya, ['kind' => 'sign_in']);
    $signer = $signsIn === 'admin' ? $admin : $this->{$signsIn};
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', null, null), 'returnTo' => null]);
    app()->instance(ConnectionOAuth::class, $oauth);
    fakeMcpServer(urls: 'mcp.example.com/*');

    if ($account === 'closed at the same moment') {
        ThreadConnectionRequest::retrieved(fn (ThreadConnectionRequest $read) => ThreadConnectionRequest::query()->whereKey($read->id)->update(['state' => 'done']));
    }

    $this->actingAs($signer)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $signer->id]])->get(route('connections.callback'))->assertRedirect();

    expect(($this->turnCount)())->toBe($driver === null ? 1 : 2)
        ->and($card->fresh()->state)->toBe($cardState);

    if ($driver !== null) {
        expect(($this->latestTurn)())->driver_user_id->toBe($this->{$driver}->id)->prompt->toContain('The connection Metabase is ready.');
    }
})->with([
    'the own account of the asker' => ['personal', 'priya', 'done', 'priya'],
    'another person with their own account' => ['personal', 'jonas', 'open', null],
    'an admin with the shared account' => ['shared', 'admin', 'done', 'priya'],
    'a card that another sign-in closed' => ['closed at the same moment', 'priya', 'done', null],
]);

it('goes on after a GitHub link only for a person who can open the repository', function (bool $canOpen) {
    ($this->turnOf)($this->jonas);
    ($this->repositoryOpensFor)($this->priya, ...($canOpen ? [$this->jonas] : []));

    app(ConnectionReadyTurn::class)->startAfterGitHubLink(ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]));

    expect(($this->turnCount)())->toBe($canOpen ? 2 : 1);
})->with(['can open it' => true, 'cannot open it' => false]);
