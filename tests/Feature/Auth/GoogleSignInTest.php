<?php

use App\Models\User;
use App\Policies\ClaudeAccountPolicy;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function fakeGoogleAccount(string $email, ?string $avatar = null, bool $isVerified = true): void
{
    $account = (new SocialiteUser)->setRaw(['email_verified' => $isVerified]);
    $account->map(['id' => $email, 'name' => 'Jane Doe', 'email' => $email, 'avatar' => $avatar]);
    Socialite::fake('google', $account);
}

beforeEach(function (): void {
    config(['services.google.allowed_domains' => 'example.com, acme.org', 'claude-accounts.admin_user_ids' => []]);
});

it('shows the sign-in page and sends the person to Google', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Continue with Google')
        ->assertSee('data-testid="google-signin"', false)
        ->assertSee('/videos/yak-sunglasses.mp4', false)
        ->assertSee('/videos/yak-sunglasses-poster.jpg', false)
        ->assertSee('href="https://geocodio.github.io/yak/"', false)
        ->assertDontSee('Team access only');

    Socialite::fake('google');

    $this->get(route('auth.google'))->assertRedirect();
});

it('creates the first person as a signed-in admin and returns them to the page they asked for', function (): void {
    fakeGoogleAccount('jane@example.com', 'https://lh3.googleusercontent.com/a/picture');
    $this->get('/settings/claude-accounts')->assertRedirect(route('login'));

    $this->get(route('auth.google.callback'))
        ->assertRedirect('/settings/claude-accounts')
        ->assertCookie(auth()->guard()->getRecallerName());

    $user = User::query()->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->only(['name', 'email', 'avatar_url', 'is_admin', 'password']))->toBe([
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'avatar_url' => 'https://lh3.googleusercontent.com/a/picture',
        'is_admin' => true,
        'password' => null,
    ]);
});

it('updates a known person, clears a picture Google no longer sends and does not promote them', function (): void {
    $user = User::factory()->create(['email' => 'jane@acme.org', 'name' => 'Old Name', 'avatar_url' => 'https://lh3.googleusercontent.com/a/old']);
    fakeGoogleAccount('jane@acme.org');

    $this->get(route('auth.google.callback'))->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    expect(User::query()->count())->toBe(1)
        ->and($user->fresh()->only(['name', 'avatar_url', 'is_admin']))->toBe(['name' => 'Jane Doe', 'avatar_url' => null, 'is_admin' => false]);
});

it('marks the address as verified at the sign-in, for a new and a known person', function (bool $isKnown): void {
    if ($isKnown) {
        User::factory()->unverified()->create(['email' => 'jane@example.com']);
    }
    fakeGoogleAccount('jane@example.com');

    $this->get(route('auth.google.callback'))->assertRedirect(route('home'));

    expect(User::query()->sole()->email_verified_at)->not->toBeNull();
})->with(['new' => [false], 'known' => [true]]);

it('leaves the address unverified when Google does not confirm it', function (): void {
    fakeGoogleAccount('jane@example.com', isVerified: false);

    $this->get(route('auth.google.callback'))->assertRedirect(route('home'));

    expect(User::query()->sole()->email_verified_at)->toBeNull();
});

it('does not verify an address that replaced the one from Google during the sign-in', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'jane@example.com', 'name' => 'Old Name']);
    User::updated(fn (User $updated) => User::query()->whereKey($updated->id)->update(['email' => 'boss@example.com']));
    fakeGoogleAccount('jane@example.com');

    $this->get(route('auth.google.callback'));

    expect($user->fresh()->only(['email', 'email_verified_at']))->toBe(['email' => 'boss@example.com', 'email_verified_at' => null]);
});

it('does not make a newcomer an admin when someone came before or admins are listed by id', function (int $others, array $listed): void {
    User::factory()->count($others)->create();
    config(['claude-accounts.admin_user_ids' => $listed]);
    fakeGoogleAccount('late@example.com');

    $this->get(route('auth.google.callback'))->assertRedirect(route('home'));

    expect(User::query()->where('email', 'late@example.com')->sole()->is_admin)->toBeFalse();
})->with([
    'a second person' => [1, []],
    'admins listed by id' => [0, [999]],
]);

it('refuses an email outside the allowed domains', function (string $email): void {
    fakeGoogleAccount($email);

    $this->get(route('auth.google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Your email domain is not authorized to access this application.']);

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
})->with([
    'another domain' => ['hacker@evil.com'],
    'a subdomain' => ['jane@sub.example.com'],
    'a longer domain with the same end' => ['jane@notexample.com'],
    'the allowed domain as a prefix' => ['jane@example.com.evil.com'],
    'two at signs' => ['jane@evil.com@example.com'],
    'no at sign' => ['example.com'],
]);

it('neither signs in nor changes a stored person whose domain is not allowed', function (): void {
    $user = User::factory()->create(['email' => 'gone@evil.com', 'name' => 'Old Name']);
    fakeGoogleAccount('gone@evil.com');

    $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

    $this->assertGuest();
    expect($user->fresh()->name)->toBe('Old Name');
});

it('lets nobody in while no domain is configured', function (?string $domains): void {
    config(['services.google.allowed_domains' => $domains]);
    fakeGoogleAccount('jane@example.com');

    $this->get(route('auth.google.callback'))->assertStatus(500);

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
})->with([null, '', ' , ']);

it('ignores an empty entry in the list of allowed domains', function (string $email, bool $isAllowed): void {
    config(['services.google.allowed_domains' => 'example.com, ,acme.org,']);
    fakeGoogleAccount($email);

    $this->get(route('auth.google.callback'))->assertRedirect(route($isAllowed ? 'home' : 'login'));

    expect(auth()->check())->toBe($isAllowed);
})->with([
    'no at sign' => ['example.com', false],
    'nothing after the at sign' => ['jane@', false],
    'the domain after the empty entry' => ['jane@acme.org', true],
]);

it('answers a password sign-in as an unknown address', function (): void {
    $this->post('/login', ['email' => 'jane@example.com', 'password' => 'secret'])->assertNotFound();
});

it('offers no way to sign in with a password, register, reset a password, use a second factor or verify an email', function (string $route): void {
    expect(Route::has($route))->toBeFalse();
})->with(['login.store', 'password.confirm.store', 'register.store', 'password.email', 'password.update', 'two-factor.login.store', 'verification.verify']);

it('counts a person as admin by the stored flag or the config list, and only admins create system accounts', function (): void {
    $flagged = User::factory()->admin()->create();
    $listed = User::factory()->create();
    $member = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$listed->id]]);
    $policy = new ClaudeAccountPolicy;

    expect(User::query()->admins()->pluck('id')->all())->toEqualCanonicalizing([$flagged->id, $listed->id])
        ->and($listed->isAdminByConfig())->toBeTrue()
        ->and($flagged->isAdminByConfig())->toBeFalse()
        ->and($policy->create($flagged, true))->toBeTrue()
        ->and($policy->create($listed, true))->toBeTrue()
        ->and($policy->create($member, true))->toBeFalse()
        ->and($policy->create($member))->toBeTrue();
});
