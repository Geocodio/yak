<?php

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\DB;

it('lists people who can see a team thread except the viewer', function () {
    $thread = Thread::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    User::factory()->create(['name' => 'Jonas Lund']);
    User::factory()->create(['name' => 'Elena Costa']);

    $response = $this->actingAs($priya)->getJson(route('threads.people.index', $thread))->assertOk();

    expect(collect($response->json('people'))->pluck('name')->all())->toBe(['Elena Costa', 'Jonas Lund'])
        ->and(array_keys($response->json('people.0')))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour']);
});

it('lists only the owner and shared people of a private thread', function () {
    $owner = User::factory()->create(['name' => 'Priya Nair']);
    $shared = User::factory()->create(['name' => 'Jonas Lund']);
    User::factory()->create(['name' => 'Elena Costa']);
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $shared->id]);

    $names = fn (User $viewer): array => collect($this->actingAs($viewer)->getJson(route('threads.people.index', $thread))->assertOk()->json('people'))->pluck('name')->all();

    expect($names($owner))->toBe(['Jonas Lund'])->and($names($shared))->toBe(['Priya Nair']);
});

it('answers 404 to a person who cannot see the thread', function () {
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);

    $this->actingAs(User::factory()->create())->getJson(route('threads.people.index', $thread))->assertNotFound();
});

it('uses a fixed number of queries', function () {
    $thread = Thread::factory()->create();
    $viewer = User::factory()->create();
    $count = function () use ($thread, $viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->getJson(route('threads.people.index', $thread))->assertOk();

        return count(DB::getQueryLog());
    };

    User::factory()->count(3)->create();
    $small = $count();
    User::factory()->count(37)->create();

    expect($count())->toBe($small);
});

it('agrees with canSee', function () {
    $owner = User::factory()->create();
    [$shared, $outsider] = User::factory()->count(2)->create()->all();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $shared->id]);
    $access = app(ThreadAccess::class);

    $listed = $access->peopleWhoCanSee($thread)->pluck('id')->sort()->values()->all();
    $seeing = User::query()->get()->filter(fn (User $user): bool => $access->canSee($user, $thread))->pluck('id')->sort()->values()->all();

    expect($listed)->toBe($seeing)->and($listed)->not->toContain($outsider->id);
});
