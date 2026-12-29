<?php

use App\Channels\GitHub\GitHubUserTokens;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config(['services.github.client_id' => 'client-id', 'services.github.client_secret' => 'client-secret']);
});

/** @param array<string, mixed> $attributes */
function personWithGitHubToken(array $attributes = []): User
{
    return User::factory()->withGitHub(1111)->create($attributes + [
        'github_access_token' => 'ghu_old',
        'github_refresh_token' => 'ghr_old',
        'github_access_token_expires_at' => now()->addHour(),
        'github_refresh_token_expires_at' => now()->addMonths(5),
    ]);
}

/** @return list<string|null> the access and refresh token and their expiry times, as stored */
function storedGitHubTokens(User $user): array
{
    $user = $user->fresh();

    return [$user->github_access_token, $user->github_refresh_token, $user->github_access_token_expires_at?->toDateTimeString(), $user->github_refresh_token_expires_at?->toDateTimeString()];
}

function fakeTokenRefresh(mixed $answer = null): void
{
    Http::fake(['github.com/login/oauth/access_token' => $answer ?? Http::response([
        'access_token' => 'ghu_new',
        'refresh_token' => 'ghr_new',
        'expires_in' => 28800,
        'refresh_token_expires_in' => 15897600,
    ])]);
}

function userToken(User $user): ?string
{
    return app(GitHubUserTokens::class)->for($user);
}

it('gives no token to a person who has none', function () {
    expect(userToken(User::factory()->create()))->toBeNull();
    Http::assertNothingSent();
});

it('returns the stored token while it lasts more than five minutes, or never expires', function (array $attributes) {
    expect(userToken(personWithGitHubToken($attributes)))->toBe('ghu_old');
    Http::assertNothingSent();
})->with([
    'five minutes and a second left' => fn () => ['github_access_token_expires_at' => now()->addSeconds(301)],
    'no expiry' => fn () => ['github_access_token_expires_at' => null, 'github_refresh_token' => null],
]);

it('refreshes a token with five minutes left, stores the new one and spreads it to the sandboxes', function () {
    fakeTokenRefresh();
    $user = personWithGitHubToken(['github_access_token_expires_at' => now()->addSeconds(300)]);

    expect(userToken($user))->toBe('ghu_new')
        ->and(storedGitHubTokens($user))->toBe(['ghu_new', 'ghr_new', now()->addSeconds(28800)->toDateTimeString(), now()->addSeconds(15897600)->toDateTimeString()]);

    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'ghr_old'
        && $request['client_id'] === 'client-id'
        && $request['client_secret'] === 'client-secret'
        && $request->hasHeader('Accept', 'application/json'));
    Queue::assertPushed(SpreadPersonGhTokenJob::class, fn (SpreadPersonGhTokenJob $job): bool => $job->userId === $user->id);
});

it('clears the tokens when the refresh token no longer works', function (array $attributes, ?array $answer) {
    if ($answer !== null) {
        fakeTokenRefresh(Http::response(...$answer));
    }
    $user = personWithGitHubToken($attributes + ['github_access_token_expires_at' => now()->subMinute()]);

    expect(userToken($user))->toBeNull()
        ->and(storedGitHubTokens($user))->toBe([null, null, null, null]);
    Http::assertSentCount($answer === null ? 0 : 1);
})->with([
    'GitHub refuses it' => [[], [['error' => 'bad_refresh_token']]],
    'it has expired' => fn () => [['github_refresh_token_expires_at' => now()->subDay()], null],
]);

it('keeps the tokens when the refresh fails for a reason that can pass', function (Closure $answer) {
    fakeTokenRefresh($answer());
    $user = personWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    $stored = storedGitHubTokens($user);

    expect(userToken($user))->toBeNull()
        ->and(storedGitHubTokens($user))->toBe($stored);
})->with([
    'another error' => [fn () => fn () => Http::response(['error' => 'incorrect_client_credentials'])],
    'GitHub cannot be reached' => [fn () => fn () => throw new ConnectionException('down')],
    'GitHub answers 503' => [fn () => fn () => Http::response('unavailable', 503)],
    'GitHub answers 429' => [fn () => fn () => Http::response('slow down', 429)],
]);

it('gives up without a request when another worker holds the refresh lock too long', function () {
    $user = personWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    Cache::lock("github-user-token:{$user->id}", 30)->get();

    expect(userToken($user))->toBeNull()
        ->and($user->fresh()->github_access_token)->toBe('ghu_old');
    Http::assertNothingSent();
});

it('uses the token another worker refreshed in the meantime', function () {
    $user = personWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    User::find($user->id)->forceFill(['github_access_token' => 'ghu_other', 'github_access_token_expires_at' => now()->addHours(8)])->save();

    expect(userToken($user))->toBe('ghu_other');
    Http::assertNothingSent();
});

it('stores nothing when the person disconnects while GitHub answers', function () {
    $user = personWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    fakeTokenRefresh(function () use ($user) {
        User::query()->whereKey($user->id)->update(['github_id' => null, 'github_access_token' => null, 'github_refresh_token' => null]);

        return Http::response(['access_token' => 'ghu_new', 'refresh_token' => 'ghr_new', 'expires_in' => 28800]);
    });

    expect(userToken($user))->toBeNull()
        ->and($user->fresh()->github_access_token)->toBeNull();
    Queue::assertNotPushed(SpreadPersonGhTokenJob::class);
});

it('clears the tokens only when the refused token is still the stored one', function () {
    $user = personWithGitHubToken();
    User::find($user->id)->forceFill(['github_access_token' => 'ghu_newer'])->save();

    app(GitHubUserTokens::class)->forgetIfStill($user, 'ghu_old');
    expect($user->fresh()->github_access_token)->toBe('ghu_newer');

    app(GitHubUserTokens::class)->forgetIfStill($user, 'ghu_newer');
    expect(storedGitHubTokens($user))->toBe([null, null, null, null]);
});

it('ends the stored token by rotating it, and any other token by revoking that one', function () {
    Http::fake([
        'api.github.com/applications/client-id/token' => Http::response(null, 204),
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_c', 'refresh_token' => 'ghr_c', 'expires_in' => 28800]),
    ]);
    $user = personWithGitHubToken(['github_access_token' => 'ghu_b']);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_a'))->toBeTrue()
        ->and($user->fresh()->github_access_token)->toBe('ghu_b');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request['access_token'] === 'ghu_a');
    Http::assertSentCount(1);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_b'))->toBeTrue()
        ->and($user->fresh()->github_access_token)->toBe('ghu_c');
    Http::assertSentCount(2);
});

it('revokes a stored token that cannot be refreshed, and counts only 204 and 404 as ended', function (int $status, bool $isEnded) {
    Http::fake(['api.github.com/applications/client-id/token' => Http::response(null, $status)]);
    $user = personWithGitHubToken(['github_refresh_token' => null, 'github_access_token_expires_at' => null]);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_old'))->toBe($isEnded)
        ->and($user->fresh()->github_access_token)->toBe($isEnded ? null : 'ghu_old');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request['access_token'] === 'ghu_old');
})->with([[204, true], [404, true], [422, false]]);

it('does not report a token as ended when the refresh did not go through', function () {
    fakeTokenRefresh(Http::response('', 503));

    expect(app(GitHubUserTokens::class)->rotateIfStill(personWithGitHubToken(), 'ghu_old'))->toBeFalse();
});
