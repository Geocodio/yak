<?php

use App\Enums\ConnectionAccess;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team]);
    $this->connection = Connection::factory()->sensitive()->create(['name' => 'Metabase', 'access' => ConnectionAccess::Chosen]);
    $this->connection->users()->attach($this->priya->id);
});

it('shows a sign-in card with a button for the person who must sign in, and none for others', function () {
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sign_in', 'state' => 'open']);
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sign_in', 'state' => 'done']);

    $forPriya = ThreadConnectionRequestsData::for($this->thread, $this->priya);
    $forSam = ThreadConnectionRequestsData::for($this->thread, $this->sam);

    expect($forPriya)->toHaveCount(1)
        ->and($forPriya[0])->toMatchArray(['kind' => 'sign_in', 'connection' => 'Metabase', 'personName' => 'Priya Shah', 'isForViewer' => true, 'canAllow' => false, 'canDecline' => false, 'whoCanAllow' => null])
        ->and($forPriya[0]['signInUrl'])->toBe('/settings/connections/' . $this->connection->public_id . '/sign-in?return=' . urlencode('/threads/' . $this->thread->public_id))
        ->and($forSam[0])->toMatchArray(['isForViewer' => false, 'signInUrl' => null]);
});

it('shows a sensitive card with what the viewer may answer, and how many others lose access', function () {
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sensitive', 'state' => 'open']);

    $forPriya = ThreadConnectionRequestsData::for($this->thread, $this->priya)[0];
    $forSam = ThreadConnectionRequestsData::for($this->thread, $this->sam)[0];

    expect($forPriya)->toMatchArray(['kind' => 'sensitive', 'canAllow' => true, 'canDecline' => true, 'whoCanAllow' => null, 'othersCount' => User::query()->count() - 1])
        ->and($forSam)->toMatchArray(['canAllow' => false, 'canDecline' => true, 'whoCanAllow' => 'Waiting for a person who may use Metabase, such as Priya Shah.']);
});

it('has no card and no extra query for a plain thread', function () {
    expect(ThreadConnectionRequestsData::for($this->thread, $this->priya))->toBe([]);
});

it('lets a person who may use the connection allow it, and shows the second person the first answer', function () {
    $request = ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sensitive', 'state' => 'open']);

    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$this->thread, $request]), ['allow' => true])->assertRedirect();
    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$this->thread, $request]), ['allow' => false])->assertRedirect();

    expect($request->fresh()->state)->toBe('allowed')->and($request->fresh()->decided_by_user_id)->toBe($this->priya->id)
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('refuses a person who may not use the connection', function () {
    $request = ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sensitive', 'state' => 'open']);

    $this->actingAs($this->sam)->post(route('threads.connection-requests.decide', [$this->thread, $request]), ['allow' => true])->assertForbidden();

    expect($request->fresh()->state)->toBe('open');
});

it('answers a card of another thread like a missing one', function () {
    $request = ThreadConnectionRequest::factory()->create(['thread_id' => Thread::factory()->create()->id, 'connection_id' => $this->connection->id, 'kind' => 'sensitive', 'state' => 'open']);

    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$this->thread, $request]), ['allow' => true])->assertNotFound();
});

/** Answers the card as the page offers it: each button that a person sees works, and the one they do not see is refused. */
it('offers only answers that count, and says who must do what', function (?string $owner, array $chosen, array $expected) {
    $people = ['Jane Cooper' => User::factory()->create(['name' => 'Jane Cooper']), 'Priya Shah' => $this->priya, 'Sam Lee' => $this->sam];
    $this->thread->update(['owner_user_id' => $owner === null ? null : $people[$owner]->id]);
    $this->connection->users()->sync(array_map(fn (string $name): int => $people[$name]->id, $chosen));
    $guard = fn (): ?string => app(ConnectionSensitivity::class)->guard($this->thread->fresh(), $this->connection, $this->priya);

    foreach ($expected as $name => $hint) {
        foreach ([true, false] as $allow) {
            ThreadConnectionRequest::query()->delete();
            ThreadShare::query()->delete();
            $this->thread->fresh()->update(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $owner === null ? null : $people[$owner]->id]);
            $guard();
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

it('the card closes by itself when nobody has to decide any more', function () {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread->update(['owner_user_id' => $jane->id, 'visibility' => ThreadVisibility::Private]);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $guard = fn (): ?string => app(ConnectionSensitivity::class)->guard($this->thread->fresh(), $this->connection, $this->priya);
    expect($guard())->toContain('Yak asked')->and(ThreadConnectionRequestsData::for($this->thread, $jane))->toHaveCount(1);

    $this->connection->users()->attach($jane->id);

    expect($guard())->toBeNull()->and(ThreadConnectionRequestsData::for($this->thread, $jane))->toBe([]);
});

it('a follow-up thread takes the rule of a sensitive connection with it', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->priya->id]);
    $this->thread->update(['repo' => $repository->slug, 'owner_user_id' => $this->priya->id, 'visibility' => ThreadVisibility::Private, 'status' => ThreadStatus::Closed]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $this->connection->id]);

    $this->actingAs($this->priya)->post(route('threads.store'), ['repo' => $repository->slug, 'mode' => 'fix', 'description' => 'Go on with the report', 'claude_account_id' => $account->id, 'follows' => $this->thread->public_id])->assertSessionHasNoErrors()->assertRedirect();

    $next = Thread::query()->withoutGlobalScopes()->where('follows_thread_id', $this->thread->id)->sole();
    expect($next->visibility)->toBe(ThreadVisibility::Private)
        ->and(fn () => app(ThreadSharing::class)->apply($next, $this->priya, ThreadShareMode::Everyone))->toThrow(ThreadActionRefused::class);
});
