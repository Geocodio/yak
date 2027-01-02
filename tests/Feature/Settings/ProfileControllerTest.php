<?php

use App\Models\User;
use App\Models\UserEmailAddress;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['name' => 'Test User', 'email' => 'test@example.com']));
});

test('profile information can be updated', function () {
    $user = User::query()->first();

    $this->patch(route('profile.update'), [
        'name' => 'New Name',
        'email' => 'new@example.com',
    ])->assertRedirect();

    $user->refresh();

    expect($user->name)->toBe('New Name');
    expect($user->email)->toBe('new@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::query()->first();

    $this->patch(route('profile.update'), [
        'name' => 'Test User',
        'email' => $user->email,
    ])->assertRedirect();

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('profile update validates required fields', function () {
    $this->patch(route('profile.update'), ['name' => '', 'email' => ''])
        ->assertSessionHasErrors(['name', 'email']);
});

test('the profile page shows the person, who has no GitHub card while unlinked', function () {
    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Profile')
            ->where('profile.name', 'Test User')
            ->where('profile.email', 'test@example.com')
            ->where('profile.directMessagesEnabled', true)
            ->where('profile.github', null)
            ->where('profile.emailToYak', null)
            ->etc());
});

test('the GitHub card says who is linked and whether pull requests open as the person, without the token', function () {
    $user = User::factory()->withGitHub()->create();
    $this->actingAs($user);
    $card = fn (): array => $this->get(route('profile.edit'))->viewData('page')['props']['profile']['github'];

    expect($card())->toMatchArray(['login' => 'amorgan', 'opensPullRequestsAsYou' => false])
        ->and($card()['linkedAt'])->toBe($user->github_linked_at->toIso8601String());

    $user->forceFill(['github_access_token' => 'ghu_secret'])->save();

    expect($card())->toMatchArray(['opensPullRequestsAsYou' => true])
        ->and(json_encode($card()))->not->toContain('ghu_secret');
});

test('with the email channel on, the page lists the inbound address and only the own sender addresses', function () {
    config()->set('yak.channels.email.webhook_password', 'secret');
    config()->set('yak.channels.email.inbound_address', 'yak@yak.example.test');
    $user = User::query()->sole();
    $confirmed = UserEmailAddress::factory()->confirmed()->for($user)->create(['email' => 'a@example.com']);
    $pending = UserEmailAddress::factory()->unconfirmed()->for($user)->create(['email' => 'b@example.com']);
    UserEmailAddress::factory()->confirmed()->create(['email' => 'someone-else@example.com']);

    $this->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('profile.emailToYak.inboundAddress', 'yak@yak.example.test')
            ->where('profile.emailToYak.addresses', [
                ['id' => $confirmed->id, 'email' => 'a@example.com', 'confirmed' => true],
                ['id' => $pending->id, 'email' => 'b@example.com', 'confirmed' => false],
            ])
            ->etc());
});

test('direct messages can be turned off and on', function () {
    $user = User::query()->first();

    $this->patch(route('profile.direct-messages.update'), ['directMessagesEnabled' => false])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('success', 'Slack direct messages turned off.');
    expect($user->refresh()->direct_messages_enabled)->toBeFalse();

    $this->patch(route('profile.direct-messages.update'), ['directMessagesEnabled' => true])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('success', 'Slack direct messages turned on.');
    expect($user->refresh()->direct_messages_enabled)->toBeTrue();

    foreach ([[], ['directMessagesEnabled' => 'maybe']] as $payload) {
        $this->patch(route('profile.direct-messages.update'), $payload)->assertSessionHasErrors('directMessagesEnabled');
    }
});

it('clears a verification that a sign-in saved after the profile request loaded the person', function (): void {
    $user = User::factory()->unverified()->create();
    $this->actingAs($user);
    User::query()->whereKey($user->id)->update(['email_verified_at' => now()]);

    $this->patch(route('profile.update'), ['name' => $user->name, 'email' => 'new@example.com'])->assertSessionHasNoErrors();

    expect($user->fresh()->only(['email', 'email_verified_at']))->toBe(['email' => 'new@example.com', 'email_verified_at' => null]);
});
