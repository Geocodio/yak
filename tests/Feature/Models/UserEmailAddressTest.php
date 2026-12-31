<?php

use App\Models\User;
use App\Models\UserEmailAddress;

it('finds a user by the sign-in address or a confirmed extra address, whatever the case and spaces', function () {
    $user = User::factory()->create(['email' => 'alex@example.org']);
    $address = UserEmailAddress::factory()->confirmed()->create(['email' => 'amorgan@example.com']);

    expect(User::findBySenderEmail('  Alex@EXAMPLE.org '))->id->toBe($user->id)
        ->and(User::findBySenderEmail('AMorgan@EXAMPLE.com '))->id->toBe($address->user_id)
        ->and(User::findBySenderEmail('  '))->toBeNull();
});

it('stores an extra address lowercased and trimmed, and finds nobody by it before it is confirmed', function () {
    $address = UserEmailAddress::factory()->unconfirmed()->create(['email' => ' Foo@Bar.COM ']);

    expect($address->email)->toBe('foo@bar.com')
        ->and($address->isConfirmed())->toBeFalse()
        ->and($address->user->emailAddresses->pluck('id')->all())->toBe([$address->id])
        ->and(User::findBySenderEmail('foo@bar.com'))->toBeNull();
});
