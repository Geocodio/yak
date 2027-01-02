<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\RepositoryPermission;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

it('refuses every route without a token, with a revoked phone and with a computer token', function (string $kind, string $error) {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    $path = appThreadPath($thread);
    $uuid = '7f2c1d9e-3b4a-4c5d-8e6f-0a1b2c3d4e5f';
    [$device, $headers] = phoneWithHeaders(['user_id' => $user->id], isPhone: $kind !== 'computer');

    if ($kind === 'revoked') {
        $device->update(['revoked_at' => now()]);
    }

    if ($kind === 'none') {
        $headers = ['X-Yak-Protocol' => '1'];
    }

    $routes = [
        ['GET', '/api/app/v1/threads'],
        ['GET', '/api/app/v1/threads/new'],
        ['GET', '/api/app/v1/threads/new/repository-access?repo=example/web'],
        ['GET', '/api/app/v1/threads/new/existing-work?repo=example/web'],
        ['POST', '/api/app/v1/threads'],
        ['GET', $path],
        ['GET', "{$path}/events"],
        ['GET', "{$path}/events/1"],
        ['POST', "{$path}/messages"],
        ['POST', "{$path}/seen"],
        ['POST', "{$path}/clarification-answers"],
        ['POST', '/api/app/v1/threads/zzzzzzzz/clarification-answers'],
        ['GET', "{$path}/share"],
        ['PUT', "{$path}/share"],
        ['PATCH', "{$path}/queued-messages/{$uuid}"],
        ['DELETE', "{$path}/queued-messages/{$uuid}"],
        ['PUT', "{$path}/files/0000000000000000000000000z/team-share"],
        ['POST', "{$path}/step-limit"],
        ['POST', "{$path}/agents/stop"],
    ];

    foreach ($routes as [$method, $uri]) {
        RateLimiter::clear('device-token-failures:127.0.0.1');
        $response = $this->json($method, $uri, [], $headers);

        expect([$method, $uri, $response->status(), $response->json('error')])->toBe([$method, $uri, 401, $error]);
    }

    expect(Thread::count())->toBe(1);
})->with([
    'no token' => ['none', 'unauthenticated'],
    'revoked phone' => ['revoked', 'device_revoked'],
    'computer token' => ['computer', 'invalid_token'],
]);

it('hides a team thread from a teammate who cannot open its repository, also without the route binding', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/app']);
    [$reader, $outsider] = User::factory()->count(2)->create();
    letOpen($repository, RepositoryPermission::Read, $reader);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'created_by_user_id' => $outsider->id]);
    $theirs = phoneHeadersFor($outsider);

    expect($this->getJson('/api/app/v1/threads?filter=everyone', $theirs)->assertOk()->json('threads'))->toBe([]);
    $this->getJson(appThreadPath($thread), phoneHeadersFor($reader))->assertOk();

    Route::bind('thread', fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    $this->getJson(appThreadPath($thread), $theirs)->assertNotFound();
    $this->getJson(appThreadPath($thread, '/events'), $theirs)->assertNotFound();
});

it('starts no thread from the app in a repository the person cannot open', function () {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $open = Repository::factory()->create(['slug' => 'acme/app']);
    $closed = Repository::factory()->create(['slug' => 'acme/closed']);
    [$person, $insider] = User::factory()->count(2)->create();
    letOpen($open, RepositoryPermission::Write, $person);
    letOpen($closed, RepositoryPermission::Write, $insider);
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $person->id]), 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);
    $headers = phoneHeadersFor($person);
    $body = ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Retry uploads', 'send_key' => '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f'];

    $this->getJson('/api/app/v1/threads/new/existing-work?repo=acme/closed', $headers)->assertNotFound();
    $this->postJson('/api/app/v1/threads', ['repo' => 'acme/closed'] + $body, $headers)
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['repo']]]);
    $this->postJson('/api/app/v1/threads', $body + ['repositories' => [['repo' => 'acme/closed', 'role' => 'context']]], $headers)
        ->assertStatus(422)->assertJsonPath('details.errors.repo.0', 'You cannot open acme/closed on GitHub, or it is not on Yak.');

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});
