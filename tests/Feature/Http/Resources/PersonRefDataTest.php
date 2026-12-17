<?php

use App\Http\Resources\PersonRefData;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\DB;

it('describes a participant with a colour from their position', function () {
    $thread = Thread::factory()->create();
    $user = User::factory()->create(['name' => 'Priya Nair', 'avatar_url' => 'https://example.test/p.png']);
    app(ThreadParticipants::class)->record($thread, User::factory()->create());
    app(ThreadParticipants::class)->record($thread, $user);

    expect(PersonRefData::for($thread, $user))->toBe([
        'id' => $user->id, 'name' => 'Priya Nair', 'firstName' => 'Priya', 'initials' => 'PN',
        'avatarUrl' => 'https://example.test/p.png', 'colour' => 2,
    ]);
});

it('wraps the colours after five people', function () {
    $thread = Thread::factory()->create();
    $people = User::factory()->count(6)->create();
    $people->each(fn (User $person) => app(ThreadParticipants::class)->record($thread, $person));

    expect(PersonRefData::for($thread, $people[4])['colour'])->toBe(5)
        ->and(PersonRefData::for($thread, $people[5])['colour'])->toBe(1);
});

it('gives a person who has not acted no colour', function () {
    $user = User::factory()->create(['name' => 'Jonas Lund']);

    expect(PersonRefData::for(Thread::factory()->create(), $user))
        ->toMatchArray(['id' => $user->id, 'firstName' => 'Jonas', 'colour' => null]);
});

it('uses the picture of the linked GitHub account when the sign-in gave none', function () {
    $user = User::factory()->create(['avatar_url' => null, 'github_login' => 'octo-cat']);

    expect(PersonRefData::for(Thread::factory()->create(), $user)['avatarUrl'])->toBe('https://github.com/octo-cat.png?size=96');
});

it('prefers the picture from the sign-in over the GitHub one', function () {
    $user = User::factory()->create(['avatar_url' => 'https://example.test/p.png', 'github_login' => 'octo-cat']);

    expect(PersonRefData::for(Thread::factory()->create(), $user)['avatarUrl'])->toBe('https://example.test/p.png');
});

it('has no picture without a sign-in picture or a GitHub account', function () {
    $user = User::factory()->create(['avatar_url' => null, 'github_login' => null]);

    expect(PersonRefData::for(Thread::factory()->create(), $user)['avatarUrl'])->toBeNull();
});

it('falls back to a stored name when the user is gone', function () {
    expect(PersonRefData::for(Thread::factory()->create(), null, 'Sam Example'))
        ->toMatchArray(['id' => null, 'name' => 'Sam Example', 'firstName' => 'Sam', 'initials' => 'SE', 'colour' => null, 'avatarUrl' => null]);
});

it('uses the whole name as the first name for a one-word name', function () {
    expect(PersonRefData::for(Thread::factory()->create(), null, 'Priya')['firstName'])->toBe('Priya');
});

it('is null with no user and no name', function () {
    expect(PersonRefData::for(Thread::factory()->create(), null))->toBeNull();
});

it('resolves several people with one query for positions', function () {
    $thread = Thread::factory()->create();
    $people = User::factory()->count(3)->create();
    $people->each(fn (User $person) => app(ThreadParticipants::class)->record($thread, $person));

    DB::enableQueryLog();
    $resolve = PersonRefData::resolver($thread);
    $colours = $people->map(fn (User $person) => $resolve($person)['colour'])->all();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($colours)->toBe([1, 2, 3])->and($queries)->toBe(1);
});
