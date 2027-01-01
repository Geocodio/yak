<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\PreviewAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Queue::fake();
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->owner = User::factory()->create();
    $this->thread = previewSandboxThread(['owner_user_id' => $this->owner->id, 'visibility' => 'private', 'preview_hostname' => 't-routes0001.yak.example.com']);
});

function previewApiCall(string $surface, string $action, Thread $thread, User $user, array $body = []): TestResponse
{
    $method = $action === 'status' ? 'GET' : 'POST';

    if ($surface === 'web') {
        return test()->actingAs($user)->json($method, "/threads/{$thread->public_id}/preview/{$action}", $body);
    }

    return test()->json($method, appThreadPath($thread, "/preview/{$action}"), $body, phoneHeadersFor($user));
}

dataset('preview routes', [
    'web status' => ['web', 'status'],
    'web heartbeat' => ['web', 'heartbeat'],
    'web warm' => ['web', 'warm'],
    'web restore' => ['web', 'restore'],
    'app status' => ['app', 'status'],
    'app heartbeat' => ['app', 'heartbeat'],
    'app warm' => ['app', 'warm'],
    'app restore' => ['app', 'restore'],
    'app ticket' => ['app', 'ticket'],
]);

it('answers 404 on a private thread to a stranger and changes nothing', function (string $surface, string $action) {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $stranger = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$stranger->id]]);

    previewApiCall($surface, $action, $this->thread, $stranger)->assertNotFound();

    Queue::assertNothingPushed();
    expect($this->thread->fresh()->preview_last_request_at)->toBeNull();
})->with('preview routes');

it('answers 401 without a sign in', function (string $surface, string $action) {
    $path = $surface === 'web' ? "/threads/{$this->thread->public_id}/preview/{$action}" : appThreadPath($this->thread, "/preview/{$action}");

    $this->json($action === 'status' ? 'GET' : 'POST', $path, [], ['X-Yak-Protocol' => '1'])->assertUnauthorized();

    Queue::assertNothingPushed();
})->with('preview routes');

it('refuses a restore to a person who may see the thread but not drive it', function (string $surface) {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturn(false);

    previewApiCall($surface, 'restore', $this->thread, $this->owner)->assertForbidden();

    Queue::assertNothingPushed();
})->with(['web', 'app']);

it('lets a person the private thread is shared with use the preview', function () {
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $guest->id]);
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    previewApiCall('web', 'status', $this->thread, $guest)->assertOk()->assertJsonPath('state', 'destroyed');
    previewApiCall('web', 'restore', $this->thread, $guest)->assertStatus(202)->assertExactJson(['ok' => true]);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('reports the state, the address of a ready preview and a running restore without running anything', function () {
    Cache::put("thread-preview:state:{$this->thread->id}", 'ready');
    previewApiCall('web', 'status', $this->thread, $this->owner)->assertOk()
        ->assertJsonPath('state', 'ready')
        ->assertJsonPath('url', 'https://t-routes0001.yak.example.com/')
        ->assertJsonPath('isRestoring', false);

    $this->thread->update(['sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null, 'blocked_reason' => 'restore_failed']);
    Cache::put("thread-preview:restore:{$this->thread->id}", true);
    previewApiCall('web', 'status', $this->thread, $this->owner)->assertOk()
        ->assertJsonPath('state', 'create_failed')
        ->assertJsonPath('url', null)
        ->assertJsonPath('isRestoring', true);
});

it('says that the server of the sandbox does not answer, whatever the dev server said last, until it answers', function (string $devServer, ThreadSandboxState $sandbox) {
    config(['yak.sandbox.servers' => 'runner-1']);
    reachableServer('runner-2');
    $this->thread->update(['sandbox_host' => 'runner-1', 'sandbox_state' => $sandbox]);
    Cache::put("thread-preview:state:{$this->thread->id}", $devServer);

    foreach (['web', 'app'] as $surface) {
        previewApiCall($surface, 'status', $this->thread, $this->owner)->assertOk()
            ->assertJsonPath('state', 'failing')
            ->assertJsonPath('error', SandboxServerUnreachable::SENTENCE)
            ->assertJsonPath('url', null);
    }

    reachableServer('runner-1');
    expect(previewApiCall('web', 'status', $this->thread, $this->owner)->json('error'))->toBeNull();
})->with([
    'starting' => ['starting', ThreadSandboxState::Running],
    'ready' => ['ready', ThreadSandboxState::Running],
    'asleep' => ['starting', ThreadSandboxState::Paused],
]);

it('records activity on a heartbeat', function (string $surface, int $status) {
    $this->thread->update(['last_activity_at' => now()->subHour()]);

    previewApiCall($surface, 'heartbeat', $this->thread, $this->owner)->assertStatus($status);

    $fresh = $this->thread->fresh();
    expect($fresh->preview_last_request_at->equalTo(now()))->toBeTrue()
        ->and($fresh->last_activity_at->equalTo(now()))->toBeTrue();
})->with([['web', 200], ['app', 204]]);

it('queues one wake for a warm, lets a retry through and throttles the rest for five seconds', function (string $surface) {
    $warm = fn (string $query = '') => previewApiCall($surface, 'warm' . $query, $this->thread, $this->owner)->assertSuccessful();
    Cache::put("thread-preview:state:{$this->thread->id}", 'failing');

    $first = $warm();
    Queue::assertNothingPushed();
    $throttled = $warm();
    $warm('?retry=1');
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->retryFailure);

    if ($surface === 'web') {
        expect($first->json('state'))->toBe('failing')->and($throttled->json('state'))->toBe('waking');
    }

    $this->travel(6)->seconds();
    Cache::forget("thread-preview:activity:{$this->thread->id}");
    $this->thread->forceFill(['preview_last_request_at' => null])->save();
    $warm();
    expect($this->thread->fresh()->preview_last_request_at)->not->toBeNull();
})->with(['web', 'app']);

it('answers a warm of the app with 204 also when the wake breaks', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    Exceptions::fake();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue down'));

    previewApiCall('app', 'warm', $this->thread, $this->owner)->assertNoContent();

    Exceptions::assertReported(RuntimeException::class);
});

it('answers the app status with the fields a stalled preview needs', function () {
    cachePreviewState($this->thread, 'failing', ['boom'], 'port closed');

    previewApiCall('app', 'status', $this->thread, $this->owner)->assertOk()->assertExactJson([
        'state' => 'failing', 'steps' => [], 'log' => ['boom'], 'error' => 'port closed', 'url' => null,
        'port' => 3000, 'coldStartCommand' => 'npm run dev',
        'setup' => ['intent' => null, 'isRunning' => false, 'endedWithoutManifest' => false],
    ]);
});

it('mints a link for the preview host that the same person can redeem once', function () {
    $response = previewApiCall('app', 'ticket', $this->thread, $this->owner, ['path' => '/pricing?a=1'])->assertOk();

    $url = (string) $response->json('url');
    expect($url)->toStartWith('https://t-routes0001.yak.example.com/_yak/auth?ticket=')
        ->and($response->json('expiresAt'))->toBe(now()->addSeconds(60)->toIso8601String());
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['to'])->toBe('/pricing?a=1')
        ->and(app(PreviewAccess::class)->redeemTicket('t-routes0001.yak.example.com', $query['ticket']))->toBe($this->owner->id);
});

it('refuses a link that cannot work', function (array $thread, array $body, ?string $suffix, int $status) {
    $this->thread->update($thread);
    config(['yak.deployments.hostname_suffix' => $suffix]);

    $response = previewApiCall('app', 'ticket', $this->thread, $this->owner, $body)->assertStatus($status);

    expect($response->json('url'))->toBeNull();
})->with([
    'a closed thread' => [['status' => 'closed'], [], 'yak.example.com', 409],
    'a local machine' => [['owner_side' => 'device'], [], 'yak.example.com', 409],
    'previews switched off' => [[], [], '', 503],
    'a path on another host' => [[], ['path' => '//evil.test'], 'yak.example.com', 422],
    'a path that is no string' => [[], ['path' => ['/']], 'yak.example.com', 422],
]);

it('gives no link to a person whom the preview host would refuse', function () {
    $this->partialMock(PreviewAccess::class)->shouldReceive('mayEnter')->andReturn(false);

    previewApiCall('app', 'ticket', $this->thread, $this->owner)->assertNotFound();
});

it('links to the host of a declared app and refuses any other name', function () {
    cachePreviewState($this->thread, 'ready', manifest: ['port' => 3000, 'coldStart' => '', 'manifest' => ['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api']]]]);
    $link = fn (string $app) => previewApiCall('app', 'ticket', $this->thread, $this->owner, ['app' => $app]);

    expect($link('api')->assertOk()->json('url'))->toStartWith('https://t-routes0001--api.yak.example.com/_yak/auth?')
        ->and($link('web')->assertOk()->json('url'))->toStartWith('https://t-routes0001.yak.example.com/_yak/auth?');
    $link('nope')->assertStatus(422)->assertJsonPath('details.errors.app.0', 'This preview has no such app.');
});

it('asks the access rule on each route, also for a thread the route lookup finds', function (string $surface, string $action) {
    $this->thread->update(['status' => $action === 'ticket' ? 'closed' : 'open', 'sandbox_state' => ThreadSandboxState::Destroyed]);
    $this->partialMock(ThreadAccess::class)->shouldReceive('canSee')->andReturn(false);

    previewApiCall($surface, $action, $this->thread, $this->owner)->assertNotFound();

    Queue::assertNothingPushed();
})->with('preview routes');
