<?php

use App\Http\Resources\PersonRefData;
use App\Models\Thread;
use App\Models\User;

/** @param  array<string, mixed>  $attributes */
function unsavedPerson(array $attributes): User
{
    return (new User)->forceFill(['id' => 7, ...$attributes]);
}

it('describes a person in a thread without shared work, with no colour and no query', function (): void {
    $user = unsavedPerson(['name' => 'Priya Nair', 'avatar_url' => 'https://example.test/p.png', 'github_login' => 'octo-cat']);

    expect(PersonRefData::for(new Thread, $user, 'Somebody Else', 99))->toBe([
        'id' => 7, 'name' => 'Priya Nair', 'firstName' => 'Priya', 'initials' => 'PN',
        'avatarUrl' => 'https://example.test/p.png', 'colour' => null,
    ]);
});

it('takes the picture of the linked GitHub account only when the sign-in gave none', function (?string $login, ?string $expected): void {
    $user = unsavedPerson(['name' => 'Jonas Lund', 'avatar_url' => null, 'github_login' => $login]);

    expect(PersonRefData::for(new Thread, $user)['avatarUrl'])->toBe($expected);
})->with([
    'linked account' => ['octo-cat', 'https://github.com/octo-cat.png?size=96'],
    'no linked account' => [null, null],
]);

it('falls back to a stored name and id when the user is gone', function (string $name, string $firstName, string $initials): void {
    expect(PersonRefData::for(new Thread, null, $name, 12))->toBe([
        'id' => 12, 'name' => $name, 'firstName' => $firstName, 'initials' => $initials, 'avatarUrl' => null, 'colour' => null,
    ]);
})->with([
    'two words' => ['Sam Example', 'Sam', 'SE'],
    'one word' => ['Priya', 'Priya', 'P'],
]);

it('is null without a user and without a name', function (?string $name): void {
    expect(PersonRefData::for(new Thread, null, $name, 12))->toBeNull();
})->with(['no name' => [null], 'blank name' => ['  ']]);
