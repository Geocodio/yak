<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\DB;

it('lists the people who can see a thread, without the viewer', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $team = Thread::factory()->create();
    $private = Thread::factory()->private($priya)->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $jonas->id]);
    $people = fn (User $viewer, Thread $thread): array => $this->actingAs($viewer)->getJson(route('threads.people.index', $thread))->assertOk()->json('people');

    $listed = $people($priya, $team);

    expect(array_column($listed, 'name'))->toBe(['Elena Costa', 'Jonas Lund'])
        ->and(array_keys($listed[0]))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour'])
        ->and(array_column($people($priya, $private), 'name'))->toBe(['Jonas Lund'])
        ->and(array_column($people($jonas, $private), 'name'))->toBe(['Priya Nair']);

    $this->actingAs($elena)->getJson(route('threads.people.index', $private))->assertNotFound();

    $access = app(ThreadAccess::class);
    $canSee = User::query()->orderBy('id')->get()->filter(fn (User $user): bool => $access->canSee($user, $private))->pluck('id')->all();

    expect($access->peopleWhoCanSee($private)->orderBy('id')->pluck('id')->all())->toBe($canSee)->toBe([$priya->id, $jonas->id]);
});

it('leaves out who cannot open the repository on GitHub', function (): void {
    [$priya, $jonas, $elena] = User::factory()->count(3)->create()->all();
    $repository = Repository::factory()->create(['slug' => 'acme/web']);
    $thread = Thread::factory()->create(['repo' => 'acme/web']);
    askGitHubWhoOpensRepositories();
    letOpen($repository, RepositoryPermission::Write, $priya, $jonas);

    $response = $this->actingAs($priya)->getJson(route('threads.people.index', $thread))->assertOk();

    expect(array_column($response->json('people'), 'id'))->toBe([$jonas->id]);
    $this->actingAs($elena)->getJson(route('threads.people.index', $thread))->assertNotFound();
});

it('reads the people with the same number of queries for a few as for many', function (): void {
    $thread = Thread::factory()->create();
    $viewer = User::factory()->create();
    $count = function () use ($thread, $viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->getJson(route('threads.people.index', $thread))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    User::factory()->count(2)->create();
    $count();
    $few = $count();
    User::factory()->count(10)->create();

    expect($count())->toBe($few);
});
