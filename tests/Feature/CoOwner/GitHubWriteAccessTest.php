<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r']);
    $this->user = User::factory()->withGitHub()->create();
    $this->access = app(GitHubWriteAccess::class);
});

function fakeCollaboratorAccess(int $permissionStatus = 200, int $userStatus = 200, string $login = 'amorgan'): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => $login], $userStatus),
        'api.github.com/repos/o/r/collaborators/*/permission' => Http::response(['role_name' => 'write'], $permissionStatus),
    ]);
}

it('asks GitHub and reads the answer', function (int $userStatus, int $permissionStatus, string $expected): void {
    fakeCollaboratorAccess($permissionStatus, $userStatus);

    expect($this->access->check($this->repository, $this->user))->toBe($expected)
        ->and($this->access->hasWriteAccess($this->repository, $this->user))->toBe($expected === 'write');
})->with([
    'a writer' => [200, 200, 'write'],
    'not a collaborator' => [200, 404, 'read'],
    'a vanished account' => [404, 200, 'read'],
    'a refusal is no answer' => [200, 403, 'error'],
]);

it('answers unlinked for a person without GitHub and asks nothing', function (): void {
    $stranger = User::factory()->create();

    expect($this->access->check($this->repository, $stranger))->toBe('unlinked')
        ->and($this->access->forPage($this->repository, $stranger, RemoteAudience::forUser($stranger)))->toBe('unlinked')
        ->and(GitHubWriteAccess::isUnread($this->repository, $stranger))->toBeFalse();
    $this->access->refresh($this->repository, $stranger, 0);
    Http::assertNothingSent();
});

it('follows a renamed login', function (): void {
    fakeCollaboratorAccess(login: 'new name');

    $this->access->check($this->repository, $this->user);

    expect($this->user->fresh()->github_login)->toBe('new name');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/o/r/collaborators/new%20name/permission');
});

it('keeps an answer for ten minutes, until it is forgotten', function (): void {
    fakeCollaboratorAccess();

    $this->access->check($this->repository, $this->user);
    $this->travel(599)->seconds();
    $this->access->check($this->repository, $this->user);
    Http::assertSentCount(3);

    $this->travel(1)->seconds();
    $this->access->check($this->repository, $this->user);
    Http::assertSentCount(5);

    $this->access->forget($this->repository, $this->user);
    $this->access->check($this->repository, $this->user);
    Http::assertSentCount(7);
});

it('reports a failed check and remembers it for a minute only', function (): void {
    Exceptions::fake();
    fakeCollaboratorAccess(500);

    expect($this->access->check($this->repository, $this->user))->toBe('error')
        ->and($this->access->check($this->repository, $this->user))->toBe('error');
    Http::assertSentCount(3);
    Exceptions::assertReportedCount(1);

    $this->travel(2)->minutes();
    $this->access->check($this->repository, $this->user);
    Http::assertSentCount(5);
});

it('grants from a fresh cached write only, and still shows a stale one while it is refreshed', function (): void {
    $key = GitHubWriteAccess::readKey($this->repository, $this->user);
    $read = fn (): array => [
        GitHubWriteAccess::isCachedWrite($this->repository, $this->user),
        GitHubWriteAccess::cachedAccess($this->repository, $this->user),
        GitHubWriteAccess::isShownAsWriter($this->repository, $this->user),
        GitHubWriteAccess::isUnread($this->repository, $this->user),
    ];

    expect($read())->toBe([false, null, false, true]);

    RemoteRead::put($key, 'write');
    expect($read())->toBe([true, 'write', true, false])
        ->and($this->access->hasWriteAccess($this->repository, $this->user))->toBeTrue();

    $this->travel(11)->minutes();
    expect($read())->toBe([false, null, false, true]);

    RemoteRead::markRefreshing($key);
    expect($read())->toBe([false, null, true, true]);

    RemoteRead::put($key, 'read');
    expect($read())->toBe([false, 'read', false, false]);

    RemoteRead::put($key, 'write');
    $this->travel(1)->seconds();
    RemoteRead::putFailure($key, 'GitHub did not answer.');
    expect($read())->toBe([false, null, false, false])
        ->and($this->access->check($this->repository, $this->user))->toBe('error')
        ->and($this->access->hasWriteAccess($this->repository, $this->user))->toBeFalse();
    Http::assertNothingSent();
});

it('answers a page at once and leaves the question to a queued job', function (): void {
    Queue::fake();

    expect($this->access->forPage($this->repository, $this->user, RemoteAudience::forUser($this->user)))->toBe('checking');

    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
    Http::assertNothingSent();
});

it('shows a page what the queued job found', function (int $permissionStatus, string $expected): void {
    Exceptions::fake();
    fakeCollaboratorAccess($permissionStatus);
    $audience = RemoteAudience::forUser($this->user);

    $this->access->forPage($this->repository, $this->user, $audience);

    expect($this->access->forPage($this->repository, $this->user, $audience))->toBe($expected);
})->with([
    'a writer' => [200, 'write'],
    'no collaborator' => [404, 'read'],
    'GitHub down' => [500, 'error'],
]);

it('does not show a page an old write when the last check failed', function (): void {
    Queue::fake();
    $key = GitHubWriteAccess::readKey($this->repository, $this->user);
    RemoteRead::put($key, 'write');
    $this->travel(1)->seconds();
    RemoteRead::putFailure($key, 'GitHub did not answer.');

    expect($this->access->forPage($this->repository, $this->user, RemoteAudience::forUser($this->user)))->toBe('error');
});

it('refreshes an answer once it is older than the job asks for', function (int $permissionStatus, ?string $expected): void {
    Exceptions::fake();
    fakeCollaboratorAccess($permissionStatus);
    $key = GitHubWriteAccess::readKey($this->repository, $this->user);
    RemoteRead::put($key, 'read');

    $this->travel(99)->seconds();
    $this->access->refresh($this->repository, $this->user, 100);
    Http::assertNothingSent();

    $this->travel(1)->seconds();
    RemoteRead::markRefreshing($key);
    $this->access->refresh($this->repository, $this->user, 100);

    expect(GitHubWriteAccess::cachedAccess($this->repository, $this->user))->toBe($expected);
    // The refresh is over, so nothing is left marked as being refreshed.
    expect(RemoteRead::whileRefreshing($key))->toBeNull();
})->with([
    'GitHub answers' => [200, 'write'],
    'GitHub is down' => [500, null],
]);
