<?php

use App\Models\Repository;
use App\Models\User;
use App\Services\ResponsiblePersonResolver;

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => ' Repo Owner ']);
    $this->repository = Repository::factory()->create(['slug' => 'my-app', 'default_responsible_user_id' => $this->owner->id]);
});

it('names the explicit person, then the starter, then the repository default', function (?string $explicit, ?string $starter, string $slug, ?string $expected) {
    expect(app(ResponsiblePersonResolver::class)->resolve($explicit, $starter, $slug))->toBe($expected);
})->with([
    'explicit' => [' Assignee ', 'Starter', 'my-app', 'Assignee'],
    'starter' => [null, 'Starter', 'my-app', 'Starter'],
    'blank names count as missing' => ['  ', '', 'my-app', 'Repo Owner'],
    'repository default' => [null, null, 'my-app', 'Repo Owner'],
    'unknown repository' => [null, null, 'unknown', null],
]);

it('returns the explicit user, then the starter, then the repository default', function () {
    [$assignee, $starter] = User::factory()->count(2)->create();
    $resolver = app(ResponsiblePersonResolver::class);

    expect($resolver->resolveUser($assignee, $starter, 'my-app')?->id)->toBe($assignee->id)
        ->and($resolver->resolveUser(null, $starter, 'my-app')?->id)->toBe($starter->id)
        ->and($resolver->resolveUser(null, null, 'my-app')?->id)->toBe($this->owner->id)
        ->and($resolver->resolveUser(null, null, 'unknown'))->toBeNull();
});

it('has nobody once the default responsible user is deleted', function () {
    $this->owner->delete();

    expect($this->repository->fresh()->default_responsible_user_id)->toBeNull()
        ->and(app(ResponsiblePersonResolver::class)->resolve(null, null, 'my-app'))->toBeNull();
});
