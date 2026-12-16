<?php

use App\Channels\GitHub\GitHubUserTokens;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    Cache::flush();
    config(['services.github.client_id' => 'client-id', 'services.github.client_secret' => 'client-secret']);
});

function userWithGitHubToken(array $attributes = []): User
{
    return User::factory()->create($attributes + [
        'github_access_token' => 'ghu_old',
        'github_refresh_token' => 'ghr_old',
        'github_access_token_expires_at' => now()->addHour(),
        'github_refresh_token_expires_at' => now()->addMonths(5),
    ]);
}

function assertTokensCleared(User $user): void
{
    $user->refresh();
    expect($user->github_access_token)->toBeNull()
        ->and($user->github_refresh_token)->toBeNull()
        ->and($user->github_access_token_expires_at)->toBeNull()
        ->and($user->github_refresh_token_expires_at)->toBeNull();
}

it('returns null without a stored token', function () {
    expect(app(GitHubUserTokens::class)->for(User::factory()->create()))->toBeNull();
    Http::assertNothingSent();
});

it('returns the stored token while it is fresh', function () {
    expect(app(GitHubUserTokens::class)->for(userWithGitHubToken()))->toBe('ghu_old');
    Http::assertNothingSent();
});

it('returns a token that never expires', function () {
    $user = userWithGitHubToken(['github_access_token_expires_at' => null, 'github_refresh_token' => null]);

    expect(app(GitHubUserTokens::class)->for($user))->toBe('ghu_old');
    Http::assertNothingSent();
});

it('refreshes a token that expires within five minutes', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response([
        'access_token' => 'ghu_new',
        'refresh_token' => 'ghr_new',
        'expires_in' => 28800,
        'refresh_token_expires_in' => 15897600,
    ])]);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->addMinutes(2)]);

    expect(app(GitHubUserTokens::class)->for($user))->toBe('ghu_new');

    $user->refresh();
    expect($user->github_access_token)->toBe('ghu_new')
        ->and($user->github_refresh_token)->toBe('ghr_new')
        ->and($user->github_access_token_expires_at->isFuture())->toBeTrue()
        ->and($user->github_refresh_token_expires_at->isAfter(now()->addMonths(5)))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'ghr_old'
        && $request['client_id'] === 'client-id'
        && $request['client_secret'] === 'client-secret'
        && $request->hasHeader('Accept', 'application/json'));
});

it('clears the token when the refresh is refused', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response(['error' => 'bad_refresh_token'])]);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    assertTokensCleared($user);
});

it('keeps the token when GitHub answers with an error that is not a bad refresh token', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response(['error' => 'incorrect_client_credentials'])]);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    expect($user->fresh()->github_refresh_token)->toBe('ghr_old')
        ->and($user->fresh()->github_access_token)->toBe('ghu_old');
});

it('clears only the token that was refused', function () {
    $user = userWithGitHubToken();
    User::find($user->id)->forceFill(['github_access_token' => 'ghu_newer'])->save();

    app(GitHubUserTokens::class)->forgetIfStill($user, 'ghu_old');
    expect($user->fresh()->github_access_token)->toBe('ghu_newer');

    app(GitHubUserTokens::class)->forgetIfStill($user, 'ghu_newer');
    assertTokensCleared($user);
});

it('clears the token when the refresh token has expired', function () {
    $user = userWithGitHubToken([
        'github_access_token_expires_at' => now()->subMinute(),
        'github_refresh_token_expires_at' => now()->subDay(),
    ]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    assertTokensCleared($user);
    Http::assertNothingSent();
});

it('keeps the token when GitHub cannot be reached', function () {
    Http::fake(['github.com/login/oauth/access_token' => fn () => throw new ConnectionException('down')]);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    expect($user->fresh()->github_refresh_token)->toBe('ghr_old');
});

it('keeps the token when GitHub answers 503', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response('unavailable', 503)]);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    expect($user->fresh()->github_refresh_token)->toBe('ghr_old')
        ->and($user->fresh()->github_access_token)->toBe('ghu_old');
});

it('returns null and keeps the token when the refresh lock times out', function () {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->once()->andReturn($lock);
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    expect($user->fresh()->github_access_token)->toBe('ghu_old');
    Http::assertNothingSent();
});

it('uses the token another worker refreshed while waiting for the lock', function () {
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    User::find($user->id)->forceFill([
        'github_access_token' => 'ghu_other',
        'github_access_token_expires_at' => now()->addHours(8),
    ])->save();

    expect(app(GitHubUserTokens::class)->for($user))->toBe('ghu_other');
    Http::assertNothingSent();
});
