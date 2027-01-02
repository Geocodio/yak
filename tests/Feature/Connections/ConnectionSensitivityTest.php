<?php

use App\Enums\ConnectionAccess;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\ThreadActionRefused;
use App\Facades\Prompts;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSharing;
use App\YakPromptBuilder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null]);
    $this->sensitivity = app(ConnectionSensitivity::class);
});

/** A sensitive connection for the given people, or for everyone when none are given. */
function sensitiveFor(User ...$chosen): Connection
{
    $connection = Connection::factory()->sensitive()->create(['name' => 'Metabase', 'access' => $chosen === [] ? ConnectionAccess::Everyone : ConnectionAccess::Chosen]);
    $connection->users()->attach(array_map(fn (User $user) => $user->id, $chosen));

    return $connection;
}

/** @param array<string, mixed> $attributes */
function sensitiveCard(Thread $thread, Connection $connection, ?User $person, array $attributes = []): ThreadConnectionRequest
{
    return ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $connection->id, 'user_id' => $person?->id, 'kind' => 'sensitive', ...$attributes]);
}

it('makes the family private at the first use and records it on the root', function () {
    $connection = sensitiveFor();
    $child = Thread::factory()->child($this->thread)->create();

    expect($this->sensitivity->guard($child, $connection, $this->priya))->toBeNull()
        ->and($this->sensitivity->guard($this->thread->fresh(), $connection, $this->priya))->toBeNull();

    expect($this->thread->fresh())->visibility->toBe(ThreadVisibility::Private)->owner_user_id->toBe($this->priya->id)
        ->and(ThreadConnectionUse::query()->sole())->toMatchArray(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
});

it('tells the open page of every thread of the family when people lose access', function (bool $wasPrivate) {
    $connection = sensitiveFor($this->priya);
    $children = Thread::factory()->count(2)->child($this->thread)->create();

    if ($wasPrivate) {
        $this->thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id]);
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->sam->id]);
    }

    $card = sensitiveCard($children[0], $connection, $this->priya);
    Event::fake([ThreadEventBroadcast::class]);

    expect($this->sensitivity->decide($card, $this->priya, true))->toBeTrue()
        ->and(app(ThreadAccess::class)->canSee($this->sam, $children[1]->fresh()))->toBeFalse();

    foreach ([$this->thread, ...$children] as $thread) {
        Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->threadId === $thread->id && isset($event->data['showKey']));
    }
})->with(['a team thread' => false, 'a thread that was private and shared' => true]);

it('tells the open page of a sub-thread when its own call makes the family private', function () {
    $child = Thread::factory()->child($this->thread)->create();
    Event::fake([ThreadEventBroadcast::class]);

    expect($this->sensitivity->guard($child, sensitiveFor(), $this->priya))->toBeNull();

    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->threadId === $child->id && isset($event->data['showKey']));
});

it('keeps the thread for the people who took part, and for the others only when the connection was chosen for them', function (bool $isChosen) {
    $jane = User::factory()->create();
    $this->thread->update(['owner_user_id' => $jane->id]);
    app(ThreadParticipants::class)->record(Thread::factory()->child($this->thread)->create(), $this->sam);
    $bystander = User::factory()->create();
    $connection = $isChosen ? sensitiveFor(...User::query()->get()->all()) : sensitiveFor();

    expect($this->sensitivity->guard($this->thread, $connection, $this->priya))->toBeNull();

    $canSee = fn (User $person): bool => app(ThreadAccess::class)->canSee($person, $this->thread->refresh());
    expect($this->thread->refresh())->visibility->toBe(ThreadVisibility::Private)->owner_user_id->toBe($jane->id)
        ->and([$canSee($this->priya), $canSee($this->sam), $canSee($jane), $canSee($bystander)])->toBe([true, true, true, $isChosen]);
})->with(['for everyone' => false, 'for chosen people' => true]);

it('shares the private thread only with people who can open its repository', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => $this->thread->repo]);
    $jane = User::factory()->create();
    letOpen($repository, RepositoryPermission::Write, $jane, $this->priya);
    $this->thread->update(['owner_user_id' => $jane->id]);
    app(ThreadParticipants::class)->record($this->thread, $this->sam);

    expect($this->sensitivity->guard($this->thread, sensitiveFor(), $this->priya))->toBeNull()
        ->and(ThreadShare::query()->where('thread_id', $this->thread->id)->pluck('user_id'))->toContain($this->priya->id)
        ->not->toContain($this->sam->id);
});

it('changes nothing for a connection that is not sensitive, and records nothing when nobody can own the thread', function () {
    $orphan = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null, 'created_by_user_id' => null]);

    expect($this->sensitivity->guard($this->thread, Connection::factory()->create(), $this->priya))->toBeNull()
        ->and($this->sensitivity->guard($orphan, sensitiveFor(), null))->toContain('cannot make it private')
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and($orphan->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadConnectionUse::query()->count())->toBe(0);
});

it('asks first while other people can see the thread, on one card for the newest turn, and lets the call pass after a yes', function () {
    $connection = sensitiveFor($this->priya);
    [$firstRun, $secondRun] = TaskRun::factory()->count(2)->create(['thread_id' => $this->thread->id])->all();

    $sentence = $this->sensitivity->guard($this->thread, $connection, $this->priya, $firstRun->id);
    $this->sensitivity->guard($this->thread, $connection, $this->priya, $secondRun->id);

    $request = ThreadConnectionRequest::query()->sole();
    expect($sentence)->toContain('Metabase holds sensitive data')
        ->and($request)->toMatchArray(['thread_id' => $this->thread->id, 'kind' => 'sensitive', 'state' => 'open', 'task_run_id' => $secondRun->id])
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team);

    expect($this->sensitivity->decide($request, $this->priya, true))->toBeTrue()
        ->and($this->sensitivity->decide($request->fresh(), $this->sam, false))->toBeFalse()
        ->and($request->fresh())->state->toBe('allowed')->decided_by_user_id->toBe($this->priya->id)
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($this->sensitivity->guard($this->thread->fresh(), $connection, $this->priya))->toBeNull();
});

it('refuses the call and keeps the thread as it is after a no', function () {
    $connection = sensitiveFor($this->priya);
    $this->sensitivity->guard($this->thread, $connection, $this->priya);

    $this->sensitivity->decide(ThreadConnectionRequest::query()->sole(), $this->priya, false);

    expect($this->sensitivity->guard($this->thread->fresh(), $connection, $this->priya))->toContain('is not read in this thread')
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadConnectionRequest::query()->count())->toBe(1);
});

it('lets only a person who may use the connection and share the thread allow, and only one who sees it decline', function () {
    $owner = User::factory()->create();
    $connection = sensitiveFor($this->priya, $owner);
    $open = sensitiveCard($this->thread, $connection, $this->priya);
    $thread = Thread::factory()->private($owner)->create();
    $closed = sensitiveCard($thread, $connection, $owner);

    expect(fn () => $this->sensitivity->decide($open, $this->sam, true))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->sensitivity->decide($closed, $this->priya, false))->toThrow(AuthorizationException::class);
    app(ThreadSharing::class)->addPerson($thread, $owner, $this->priya);
    expect(fn () => $this->sensitivity->decide($closed, $this->priya, true))->toThrow(AuthorizationException::class)
        ->and([$open->fresh()->state, $closed->fresh()->state])->toBe(['open', 'open'])
        ->and($this->thread->fresh())->visibility->toBe(ThreadVisibility::Team)->owner_user_id->toBeNull()
        ->and($thread->fresh()->owner_user_id)->toBe($owner->id);
});

it('shares such a thread only with people who may use the connection', function () {
    $connection = sensitiveFor($this->priya, $this->sam);
    $this->sensitivity->guard($this->thread, $connection, $this->priya);
    $outsider = User::factory()->create();
    $sharing = app(ThreadSharing::class);

    expect(fn () => $sharing->apply($this->thread, $this->priya, ThreadShareMode::People, [$outsider->id]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $sharing->apply($this->thread, $this->priya, ThreadShareMode::Everyone))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $sharing->addPerson($this->thread, $this->priya, $outsider))->toThrow(ThreadActionRefused::class);

    $sharing->addPerson($this->thread, $this->priya, $this->sam);
    $sharing->apply($this->thread, $this->priya, ThreadShareMode::People, [$this->sam->id]);

    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('copies the uses to another thread once', function () {
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id]);
    $next = Thread::factory()->create();

    $this->sensitivity->copyUses($this->thread, $next);
    $this->sensitivity->copyUses($this->thread, $next);

    expect(ThreadConnectionUse::query()->where('root_thread_id', $next->id)->count())->toBe(1);
});

it('gives a follow-up thread the rule of the sensitive connection', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->priya->id]);
    $this->thread->update(['repo' => $repository->slug, 'owner_user_id' => $this->priya->id, 'visibility' => ThreadVisibility::Private, 'status' => ThreadStatus::Closed]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => sensitiveFor($this->priya)->id]);

    $this->actingAs($this->priya)->post(route('threads.store'), ['repo' => $repository->slug, 'mode' => 'fix', 'description' => 'Go on with the report', 'claude_account_id' => $account->id, 'follows' => $this->thread->public_id])->assertSessionHasNoErrors()->assertRedirect();

    $next = Thread::query()->withoutGlobalScopes()->where('follows_thread_id', $this->thread->id)->sole();
    expect($next->visibility)->toBe(ThreadVisibility::Private)
        ->and(fn () => app(ThreadSharing::class)->apply($next, $this->priya, ThreadShareMode::Everyone))->toThrow(ThreadActionRefused::class);
});

it('puts the rule in the prompt of a thread that used a sensitive connection', function () {
    [$thread, $task] = threadWithTask();

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->not->toContain('SENSITIVE DATA:');

    $this->sensitivity->guard($thread, sensitiveFor(), $this->priya);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread->fresh()))->toContain('SENSITIVE DATA:')->toContain('pull request title')->toContain('commit message');
});

it('keeps closed what a removed connection closed', function () {
    $connection = sensitiveFor($this->priya);
    $child = Thread::factory()->child($this->thread)->create();
    $this->sensitivity->guard($this->thread, $connection, $this->priya);
    $this->sensitivity->decide(ThreadConnectionRequest::query()->sole(), $this->priya, true);

    $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();

    expect($this->sensitivity->mayOpenFilesOf($child, $this->sam))->toBeFalse()
        ->and($this->sensitivity->mayOpenFilesOf($child, null))->toBeFalse()
        ->and($this->sensitivity->mayOpenFilesOf($child, $this->priya))->toBeTrue()
        ->and(fn () => app(ThreadSharing::class)->addPerson($this->thread->fresh(), $this->priya, $this->sam))->toThrow(ThreadActionRefused::class)
        ->and($this->sensitivity->mayCarryInto(Thread::factory()->create(), $this->thread))->toBeFalse()
        ->and(YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $this->thread->id]), $this->thread->fresh()))->toContain(trim(Prompts::render('partials-sensitive-connections')));
});

it('keeps the files open for the people of a connection that is turned off, and only for them', function () {
    $connection = sensitiveFor($this->priya);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $connection->update(['is_active' => false]);

    expect($this->sensitivity->mayOpenFilesOf($this->thread, $this->priya))->toBeTrue()
        ->and($this->sensitivity->mayOpenFilesOf($this->thread, $this->sam))->toBeFalse();
});

it('asks before text of a thread that read a removed connection goes into an open thread', function () {
    $connection = sensitiveFor($this->priya);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();
    $current = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->priya->id]);

    expect($this->sensitivity->carryInto($current, $this->thread, $this->priya, null))->toBeFalse();

    $card = ThreadConnectionRequestsData::for($current->fresh(), $this->priya)[0];
    expect($card)->toMatchArray(['connection' => 'Metabase', 'canAllow' => true]);
    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$current, $card['id']]), ['allow' => true])->assertRedirect();
    expect($current->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('never puts the turn of another thread on a card', function (string $from) {
    $connection = sensitiveFor($this->priya);
    $target = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->priya->id]);
    $own = TaskRun::factory()->create(['thread_id' => $target->id]);
    $other = $from === 'sub-thread' ? Thread::factory()->child($target)->create() : $this->thread;
    $foreign = TaskRun::factory()->create(['thread_id' => $other->id]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $ask = function () use ($from, $connection, $target, $other, $foreign): void {
        if ($from === 'sub-thread') {
            $this->sensitivity->guard($other, $connection, $this->priya, $foreign->id);
        } else {
            expect(fn () => ThreadTarget::carryFromCaller(new ToolCaller($this->priya, $this->thread, ToolSource::Thread), $target))->toThrow(ToolRefused::class);
        }
    };
    $card = fn () => ThreadConnectionRequest::query()->where('thread_id', $target->id)->sole();

    $ask();
    expect($card()->task_run_id)->toBeNull();

    // The turn of the thread itself stays on an open card when another thread asks again.
    $this->sensitivity->guard($target, $connection, $this->priya, $own->id);
    $ask();
    expect($card()->task_run_id)->toBe($own->id);
})->with(['moved text', 'sub-thread']);

it('shows a sign-in card with a button only for the person who must sign in', function () {
    $connection = sensitiveFor($this->priya);
    expect(ThreadConnectionRequestsData::for($this->thread, $this->priya))->toBe([]);
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id]);
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id, 'state' => 'done']);

    $forPriya = ThreadConnectionRequestsData::for($this->thread, $this->priya);
    $forSam = ThreadConnectionRequestsData::for($this->thread, $this->sam);

    expect($forPriya)->toHaveCount(1)
        ->and($forPriya[0])->toMatchArray(['kind' => 'sign_in', 'connection' => 'Metabase', 'personName' => 'Priya Shah', 'isForViewer' => true, 'canAllow' => false, 'canDecline' => false, 'whoCanAllow' => null, 'othersCount' => 0,
            'signInUrl' => '/settings/connections/' . $connection->public_id . '/sign-in?return=' . urlencode('/threads/' . $this->thread->public_id)])
        ->and($forSam[0])->toMatchArray(['isForViewer' => false, 'signInUrl' => null]);
});

it('counts on a sensitive card how many others lose access', function () {
    $connection = sensitiveFor($this->priya);
    sensitiveCard($this->thread, $connection, $this->priya);

    expect(ThreadConnectionRequestsData::for($this->thread, $this->priya)[0])
        ->toMatchArray(['kind' => 'sensitive', 'canAllow' => true, 'canDecline' => true, 'whoCanAllow' => null, 'signInUrl' => null, 'othersCount' => User::query()->count() - 1]);
});

it('answers a card of another thread like a missing one and refuses a person who may not use the connection', function () {
    $connection = sensitiveFor($this->priya);
    $elsewhere = sensitiveCard(Thread::factory()->create(), $connection, $this->priya);
    $here = sensitiveCard($this->thread, $connection, $this->priya);

    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$this->thread, $elsewhere]), ['allow' => true])->assertNotFound();
    $this->actingAs($this->sam)->post(route('threads.connection-requests.decide', [$this->thread, $here]), ['allow' => true])->assertForbidden();

    expect([$elsewhere->fresh()->state, $here->fresh()->state])->toBe(['open', 'open']);
});

/** Each button that a person sees works, and the one that they do not see is refused. */
it('offers only answers that count, and says who must do what', function (?string $owner, array $chosen, array $expected) {
    $people = ['Jane Cooper' => User::factory()->create(['name' => 'Jane Cooper']), 'Priya Shah' => $this->priya, 'Sam Lee' => $this->sam];
    $this->thread->update(['owner_user_id' => $owner === null ? null : $people[$owner]->id]);
    $connection = sensitiveFor(...array_map(fn (string $name): User => $people[$name], $chosen));
    if ($chosen === []) {
        $connection->update(['access' => ConnectionAccess::Chosen]);
    }

    foreach ($expected as $name => $hint) {
        foreach ([true, false] as $allow) {
            ThreadConnectionRequest::query()->delete();
            ThreadShare::query()->delete();
            $this->thread->fresh()->update(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $owner === null ? null : $people[$owner]->id]);
            $this->sensitivity->guard($this->thread->fresh(), $connection, $this->priya);
            $card = ThreadConnectionRequestsData::for($this->thread->fresh(), $people[$name])[0];
            $isOffered = $allow ? $card['canAllow'] : $card['canDecline'];

            $this->actingAs($people[$name])->post(route('threads.connection-requests.decide', [$this->thread, $card['id']]), ['allow' => $allow])->assertStatus($isOffered ? 302 : 403);

            expect($card['whoCanAllow'])->toBe($hint)->and($card['canAllow'])->toBe($hint === null)->and($card['canDecline'])->toBeTrue()
                ->and(ThreadConnectionRequest::query()->sole()->state)->toBe($isOffered ? ($allow ? 'allowed' : 'declined') : 'open');
        }
    }
})->with([
    'the owner may use it' => ['Jane Cooper', ['Jane Cooper', 'Priya Shah'], [
        'Jane Cooper' => null,
        'Priya Shah' => 'Waiting for Jane Cooper, the owner of this thread.',
        'Sam Lee' => 'Waiting for Jane Cooper, the owner of this thread.',
    ]],
    'the owner may not use it' => ['Jane Cooper', ['Priya Shah'], [
        'Jane Cooper' => 'You own this thread, but you may not use Metabase. An admin can add you in Settings, Connections.',
        'Priya Shah' => 'Jane Cooper owns this thread, but may not use Metabase. An admin can add Jane Cooper in Settings, Connections.',
        'Sam Lee' => 'Jane Cooper owns this thread, but may not use Metabase. An admin can add Jane Cooper in Settings, Connections.',
    ]],
    'nobody owns the thread' => [null, ['Jane Cooper', 'Priya Shah'], [
        'Priya Shah' => null,
        'Sam Lee' => 'Waiting for a person who may use Metabase, such as Jane Cooper or Priya Shah.',
    ]],
    'nobody may use it' => [null, [], ['Sam Lee' => 'Nobody may use Metabase. An admin can add people in Settings, Connections.']],
]);

it('closes the card by itself when nobody has to decide any more', function () {
    $jane = User::factory()->create();
    $connection = sensitiveFor($this->priya);
    $this->thread->update(['owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Private]);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $guard = fn (): ?string => $this->sensitivity->guard($this->thread->fresh(), $connection, $this->priya);
    expect($guard())->toContain('Yak asked')->and(ThreadConnectionRequestsData::for($this->thread, $jane))->toHaveCount(1);

    $connection->users()->attach($jane->id);

    expect($guard())->toBeNull()->and(ThreadConnectionRequestsData::for($this->thread, $jane))->toBe([]);
});
