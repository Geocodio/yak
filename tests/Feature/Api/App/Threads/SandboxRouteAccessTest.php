<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Jobs\RetryRepositorySetupJob;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

// Who may use the preview, file, terminal, environment and retry routes of the app. What each route does is in the files beside this one.

beforeEach(function () {
    config(['app.url' => 'https://yak.example.test', 'yak.deployments.hostname_suffix' => 'yak.example.com']);
    shellsReadyForNewThreads();
    Queue::fake();

    $this->owner = User::factory()->create();
    $this->thread = appPreviewThread($this->owner, ['visibility' => 'private', 'repo' => 'example/web']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/web']);
    $this->row = ThreadRepository::factory()->changes()->failed()->create(['thread_id' => $this->thread->id, 'repo' => 'example/docs']);
});

/** @return array<string, array{0: string, 1: string, 2?: array<string, string>}> method, path below the thread, body */
function sandboxAccessRoutes(int $row): array
{
    return [
        'status' => ['GET', '/preview/status'],
        'warm' => ['POST', '/preview/warm'],
        'heartbeat' => ['POST', '/preview/heartbeat'],
        'ticket' => ['POST', '/preview/ticket'],
        'preview restore' => ['POST', '/preview/restore'],
        'tree' => ['GET', '/files?scope=repo'],
        'sandbox tree' => ['GET', '/files?scope=sandbox'],
        'search' => ['GET', '/files/search?scope=repo&q=a'],
        'content' => ['GET', '/files/content?scope=repo&path=a.txt'],
        'sandbox content' => ['GET', '/files/content?scope=sandbox&path=/home/yak/a.txt'],
        'save' => ['PUT', '/files/content', ['scope' => 'repo', 'path' => 'a.txt', 'content' => 'x', 'base_sha256' => '']],
        'terminal' => ['POST', '/terminal-sessions'],
        'environment' => ['GET', '/environment'],
        'repository retry' => ['POST', "/repositories/{$row}/retry"],
        'restore retry' => ['POST', '/restore/retry'],
    ];
}

it('refuses every route without the token of a phone or a Mac', function (string $case, string $error) {
    $headers = ['X-Yak-Protocol' => '1'];

    if ($case !== 'none') {
        [$device, $headers] = phoneWithHeaders(['user_id' => $this->owner->id], isPhone: $case === 'revoked');
        $case === 'revoked' && $device->update(['revoked_at' => now()]);
    }

    foreach (sandboxAccessRoutes($this->row->id) as $route) {
        $this->json($route[0], appThreadPath($this->thread, $route[1]), $route[2] ?? [], $headers)
            ->assertUnauthorized()->assertJsonPath('error', $error);
    }

    Queue::assertNothingPushed();
})->with([
    ['none', 'unauthenticated'],
    ['revoked', 'device_revoked'],
    ['computer', 'invalid_token'],
]);

it('lets a Mac read a thread', function () {
    $this->getJson(appThreadPath($this->thread, '/preview/status'), macWithHeaders(['user_id' => $this->owner->id])[1])->assertOk();
});

/**
 * Turns the thread into one the returned person may not see: a private thread that is not shared with them, or their own
 * thread in a repository that they cannot open on GitHub.
 */
function sandboxAccessOutsider(string $reason, User $owner): User
{
    if ($reason === 'private') {
        return User::factory()->create();
    }

    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'example/web', 'github_visibility' => 'private']), RepositoryPermission::Write, User::factory()->create());

    return $owner;
}

dataset('sandbox access reasons', ['private', 'repository']);

it('answers a hidden thread like a missing one on every route and leaves it alone', function (string $reason) {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $headers = [...phoneHeadersFor(sandboxAccessOutsider($reason, $this->owner)), 'Origin' => 'https://yak.example.test'];
    Queue::fake();

    foreach (sandboxAccessRoutes($this->row->id) as $name => $route) {
        $request = fn (string $key) => $this->json($route[0], "/api/app/v1/threads/{$key}{$route[1]}", $route[2] ?? [], $headers);
        $missing = $request('zzzzzzzz')->assertNotFound()->json();

        foreach ([$this->thread->public_id, (string) $this->thread->id] as $key) {
            $response = $request($key);
            expect([$name, $response->status(), $response->json()])->toBe([$name, 404, $missing]);
        }
    }

    $thread = Thread::withoutGlobalScopes()->find($this->thread->id);
    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($thread->preview_last_request_at)->toBeNull()
        ->and($thread->restore_requested_at)->toBeNull();
    Queue::assertNothingPushed();
})->with('sandbox access reasons');

it('still refuses a hidden thread on each route when the lookup lets it through', function (string $reason) {
    Route::bind('thread', fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused, 'preview_hostname' => null]);
    $headers = [...phoneHeadersFor(sandboxAccessOutsider($reason, $this->owner)), 'Origin' => 'https://yak.example.test'];
    Queue::fake();
    // The reads of the repository have no check of their own behind the lookup: they only must not wake the sandbox.
    $expected = ['tree' => 409, 'search' => 409, 'content' => 409, 'sandbox tree' => 403, 'sandbox content' => 403];

    foreach (sandboxAccessRoutes($this->row->id) as $name => $route) {
        $response = $this->json($route[0], appThreadPath($this->thread, $route[1]), $route[2] ?? [], $headers);

        expect([$name, $response->status()])->toBe([$name, $expected[$name] ?? 404]);

        if ($response->status() === 409) {
            expect($response->json('details.state'))->toBe('asleep');
        }
    }

    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->preview_hostname)->toBeNull()
        ->and(ThreadRepository::query()->find($this->row->id)->setup_status)->toBe($this->row->setup_status);
    Queue::assertNothingPushed();
})->with('sandbox access reasons');

it('offers no edit and no restore to a person who cannot drive the thread', function () {
    Route::bind('thread', fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    $headers = phoneHeadersFor(User::factory()->create());
    $path = appThreadPath($this->thread, '/files/content?scope=repo&path=a.txt');

    $this->getJson($path, $headers)->assertJsonPath('canEdit', false);

    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $this->getJson($path, $headers)->assertStatus(409)->assertJsonPath('details.canRestore', false);
});

it('opens the thread to a person once GitHub lets them into its repository', function () {
    $owner = sandboxAccessOutsider('repository', $this->owner);
    letOpen(Repository::query()->withoutVisibilityScope()->where('slug', 'example/web')->sole(), RepositoryPermission::Write, $owner);

    $this->getJson(appThreadPath($this->thread, '/environment'), phoneHeadersFor($owner))->assertOk();
});

it('lets a share recipient through on every route', function () {
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$recipient->id]);
    $headers = [...phoneHeadersFor($recipient), 'Origin' => 'https://yak.example.test'];

    foreach (sandboxAccessRoutes($this->row->id) as $route) {
        assertReachesTheAction($this->json($route[0], appThreadPath($this->thread, $route[1]), $route[2] ?? [], $headers));
    }

    Queue::assertPushed(WakeThreadPreviewJob::class);
    Queue::assertPushed(RetryRepositorySetupJob::class);
});
