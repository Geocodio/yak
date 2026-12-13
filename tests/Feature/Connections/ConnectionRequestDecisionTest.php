<?php

use App\Enums\ConnectionAccess;
use App\Enums\ThreadVisibility;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\User;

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
        ->and($forPriya[0])->toMatchArray(['kind' => 'sign_in', 'connection' => 'Metabase', 'personName' => 'Priya Shah', 'isForViewer' => true, 'canDecide' => false])
        ->and($forPriya[0]['signInUrl'])->toBe('/settings/connections/' . $this->connection->public_id . '/sign-in?return=' . urlencode('/threads/' . $this->thread->public_id))
        ->and($forSam[0])->toMatchArray(['isForViewer' => false, 'signInUrl' => null]);
});

it('shows a sensitive card to the people who may decide, with how many others lose access', function () {
    ThreadConnectionRequest::factory()->create(['thread_id' => $this->thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'kind' => 'sensitive', 'state' => 'open']);

    $forPriya = ThreadConnectionRequestsData::for($this->thread, $this->priya)[0];
    $forSam = ThreadConnectionRequestsData::for($this->thread, $this->sam)[0];

    expect($forPriya)->toMatchArray(['kind' => 'sensitive', 'canDecide' => true, 'othersCount' => User::query()->count() - 1])
        ->and($forSam['canDecide'])->toBeFalse();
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
