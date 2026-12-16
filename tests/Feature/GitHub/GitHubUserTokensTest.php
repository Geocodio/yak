<?php

use App\Channels\GitHub\GitHubUserTokens;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\InstallThreadGhTokenJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Cache::flush();
    config(['services.github.client_id' => 'client-id', 'services.github.client_secret' => 'client-secret']);
});

function userWithGitHubToken(array $attributes = []): User
{
    return User::factory()->withGitHub(random_int(1000, 999999))->create($attributes + [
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

function fakeGitHubRefresh(string $accessToken = 'ghu_new'): void
{
    Http::fake(['github.com/login/oauth/access_token' => Http::response([
        'access_token' => $accessToken,
        'refresh_token' => 'ghr_new',
        'expires_in' => 28800,
        'refresh_token_expires_in' => 15897600,
    ])]);
}

it('rotate refreshes a token that is still fresh', function () {
    Queue::fake();
    fakeGitHubRefresh();
    $user = userWithGitHubToken();

    expect(app(GitHubUserTokens::class)->rotate($user))->toBe('ghu_new')
        ->and($user->refresh()->github_access_token)->toBe('ghu_new');
    Queue::assertPushed(SpreadPersonGhTokenJob::class, fn ($job) => $job->userId === $user->id);
});

it('rotate returns the stored token when the app does not expire tokens', function () {
    Queue::fake();
    $user = userWithGitHubToken(['github_access_token_expires_at' => null, 'github_refresh_token' => null]);

    expect(app(GitHubUserTokens::class)->rotate($user))->toBe('ghu_old');
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('rotateIfStill rotates the stored token and revokes one that is not stored', function () {
    Queue::fake();
    Http::fake(['api.github.com/applications/client-id/token' => Http::response(null, 204), '*' => fn () => Http::response(['access_token' => 'ghu_c', 'refresh_token' => 'ghr_c', 'expires_in' => 28800])]);
    $user = userWithGitHubToken(['github_access_token' => 'ghu_b']);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_a'))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request['access_token'] === 'ghu_a');
    expect($user->fresh()->github_access_token)->toBe('ghu_b');

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_b'))->toBeTrue();
    expect($user->fresh()->github_access_token)->toBe('ghu_c');
});

it('revokeGrant deletes the grant with the app credentials', function () {
    Http::fake(['api.github.com/*' => Http::response(null, 204)]);

    app(GitHubUserTokens::class)->revokeGrant(userWithGitHubToken());

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/applications/client-id/grant'
        && $request->header('Authorization') === ['Basic ' . base64_encode('client-id:client-secret')]
        && $request['access_token'] === 'ghu_old');
});

it('revokeGrant treats a missing grant as done', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    app(GitHubUserTokens::class)->revokeGrant(userWithGitHubToken());

    Http::assertSentCount(1);
});

it('revokeGrant throws on a server error', function () {
    Http::fake(['api.github.com/*' => Http::response(null, 502)]);

    app(GitHubUserTokens::class)->revokeGrant(userWithGitHubToken());
})->throws(RequestException::class);

it('the spread job reinstalls the person\'s running sandboxes only', function () {
    $person = User::factory()->withGitHub(1111)->create();
    $person->forceFill(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token'])->save();
    $other = User::factory()->withGitHub(2222)->create();
    $other->forceFill(['github_access_token' => 'ghu_other', 'github_refresh_token' => 'ghr_other'])->save();

    $make = function (?User $user) {
        [$thread, $task] = threadWithTask();
        $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
        ThreadTurnMessage::factory()->create([
            'task_run_id' => $run->id,
            'kind' => TurnMessageKind::Prompt,
            'text' => 'Do it',
            'source' => $user === null ? 'system' : 'thread',
            'author_user_id' => $user?->id,
            'author_name' => $user?->name,
        ]);

        return $thread;
    };

    $mine = $make($person);
    $make($other);
    $make(null);

    Queue::fake();

    app()->call([new SpreadPersonGhTokenJob($person->id), 'handle']);

    Queue::assertPushed(InstallThreadGhTokenJob::class, 1);
    Queue::assertPushed(InstallThreadGhTokenJob::class, fn ($job) => $job->threadId === $mine->id);
});

it('the install job reinstalls a running open thread and skips a closed one', function () {
    [$running] = threadWithTask();
    $running->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
    [$closed] = threadWithTask();
    $closed->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'status' => ThreadStatus::Closed])->save();

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('install')->once()->with(Mockery::on(fn (Thread $thread) => $thread->id === $running->id));

    app()->call([new InstallThreadGhTokenJob($running->id), 'handle'], ['credentials' => $credentials]);
    app()->call([new InstallThreadGhTokenJob($closed->id), 'handle'], ['credentials' => $credentials]);
});

it('for() dispatches the spread job when it refreshes an expired token', function () {
    Queue::fake();
    fakeGitHubRefresh();
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);

    expect(app(GitHubUserTokens::class)->for($user))->toBe('ghu_new');
    Queue::assertPushed(SpreadPersonGhTokenJob::class, fn ($job) => $job->userId === $user->id);
});

it('rotateIfStill revokes the exact token when the app has no refresh token', function () {
    Http::fake(['api.github.com/applications/client-id/token' => Http::response(null, 204)]);
    $user = userWithGitHubToken(['github_refresh_token' => null, 'github_access_token_expires_at' => null]);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_old'))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request['access_token'] === 'ghu_old');
});

it('rotateIfStill counts a 404 as ended and a 422 as not', function () {
    $user = userWithGitHubToken(['github_refresh_token' => null]);
    Http::fake(['api.github.com/applications/client-id/token' => Http::sequence()->push(null, 404)->push(null, 422)]);

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_old'))->toBeTrue();
    $again = userWithGitHubToken(['github_refresh_token' => null]);
    expect(app(GitHubUserTokens::class)->rotateIfStill($again, 'ghu_old'))->toBeFalse()
        ->and($again->fresh()->github_access_token)->toBe('ghu_old');
});

it('rotateIfStill reports a refresh that did not go through as not ended', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response('', 503)]);
    $user = userWithGitHubToken();

    expect(app(GitHubUserTokens::class)->rotateIfStill($user, 'ghu_old'))->toBeFalse();
});

it('a refresh that races a disconnect stores nothing', function () {
    Queue::fake();
    $user = userWithGitHubToken(['github_access_token_expires_at' => now()->subMinute()]);
    Http::fake(['github.com/login/oauth/access_token' => function () use ($user) {
        User::query()->whereKey($user->id)->update(['github_id' => null, 'github_access_token' => null, 'github_refresh_token' => null]);

        return Http::response(['access_token' => 'ghu_new', 'refresh_token' => 'ghr_new', 'expires_in' => 28800]);
    }]);

    expect(app(GitHubUserTokens::class)->for($user))->toBeNull();
    expect($user->fresh()->github_access_token)->toBeNull();
    Queue::assertNotPushed(SpreadPersonGhTokenJob::class);
});
