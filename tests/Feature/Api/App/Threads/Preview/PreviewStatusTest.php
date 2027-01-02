<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    Queue::fake();
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = appPreviewThread($this->owner);
    $this->headers = phoneHeadersFor($this->owner);
    $this->statusPath = appThreadPath($this->thread, '/preview/status');
});

it('reports a ready preview with its address', function () {
    cachePreviewState($this->thread, 'ready');

    $response = $this->getJson($this->statusPath, $this->headers)->assertOk()->assertExactJson([
        'state' => 'ready', 'steps' => [], 'log' => [], 'error' => null,
        'url' => 'https://t-k3m9p2qa7x.yak.example.com/',
        'port' => 3000, 'coldStartCommand' => 'npm run dev',
        'setup' => ['intent' => null, 'isRunning' => false, 'endedWithoutManifest' => false],
    ]);

    ContractFixture::assertMatches('app', 'thread-preview-status', $response->json());
});

it('reports a starting dev server with its steps and log, and assigns no host yet', function () {
    $this->thread->update(['preview_hostname' => null]);
    cachePreviewState($this->thread, 'starting', ['> example-web@1.0.0 dev', '> vite --port 3000']);

    $response = $this->getJson($this->statusPath, $this->headers)->assertOk()
        ->assertJsonPath('state', 'starting_dev_server')
        ->assertJsonPath('steps', ['Waking the sandbox', 'Starting the dev server'])
        ->assertJsonPath('log', ['> example-web@1.0.0 dev', '> vite --port 3000'])
        ->assertJsonPath('url', null)
        ->assertJsonPath('error', null);

    ContractFixture::assertMatches('app', 'thread-preview-status-starting', $response->json());
    expect($this->thread->fresh()->preview_hostname)->toBeNull();
});

it('reports a failing dev server while Yak fixes it, like the thread page does', function () {
    cachePreviewState($this->thread, 'failing', ['> example-web@1.0.0 dev', 'Error: Cannot find module \'vite\''], 'The dev server exited before it answered on port 3000.');
    runningPreviewSetup($this->thread, 'fix_preview');

    $response = $this->getJson($this->statusPath, $this->headers)->assertOk()
        ->assertJsonPath('state', 'failing')
        ->assertJsonPath('error', 'The dev server exited before it answered on port 3000.')
        ->assertJsonPath('log', ['> example-web@1.0.0 dev', 'Error: Cannot find module \'vite\''])
        ->assertJsonPath('url', null)
        ->assertJsonPath('setup', ['intent' => 'fix_preview', 'isRunning' => true, 'endedWithoutManifest' => false]);
    ContractFixture::assertMatches('app', 'thread-preview-status-failing', $response->json());

    $preview = $this->getJson(appThreadPath($this->thread), $this->headers)->assertOk()->json('thread.preview');
    expect([$preview['port'], $preview['coldStartCommand'], $preview['setup']])
        ->toBe([$response->json('port'), $response->json('coldStartCommand'), $response->json('setup')]);
});

it('says the add request ended without a manifest', function () {
    cachePreviewState($this->thread, 'no_manifest', manifest: null);
    runningPreviewSetup($this->thread, 'add_preview_manifest', TurnState::Completed);

    $this->getJson($this->statusPath, $this->headers)->assertOk()
        ->assertJsonPath('setup', ['intent' => 'add_preview_manifest', 'isRunning' => false, 'endedWithoutManifest' => true]);
});

it('reports each other state without running anything', function () {
    $expect = function (array $attributes, string $state, ?string $error = null): void {
        $this->thread->forceFill($attributes)->save();
        Queue::fake();

        $response = $this->getJson($this->statusPath, $this->headers)->assertOk();

        expect($response->json('state'))->toBe($state)
            ->and($response->json('url'))->toBeNull()
            ->and($response->json('error'))->toBe($error)
            ->and($response->json('log'))->toBe([]);
        Queue::assertNothingPushed();
    };

    // A running sandbox with nothing cached yet.
    $expect([], 'starting_dev_server');
    $this->getJson($this->statusPath, $this->headers)->assertJsonPath('port', null)->assertJsonPath('coldStartCommand', null);

    cachePreviewState($this->thread, 'no_manifest', manifest: null);
    $expect([], 'no_manifest');
    cachePreviewState($this->thread, 'invalid_manifest', error: 'The preview file has no port.', manifest: null);
    $expect([], 'invalid_manifest', 'The preview file has no port.');

    $expect(['sandbox_state' => ThreadSandboxState::Paused], 'waking_sandbox');
    $expect(['blocked_reason' => ThreadBlockReason::WaitingForSandbox], 'waiting_for_slot');
    $expect(['blocked_reason' => null, 'sandbox_state' => ThreadSandboxState::None], 'destroyed');
    $expect(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null], 'destroyed');
    $expect(['owner_side' => ThreadOwnerSide::Device], 'local_machine');
    $expect(['status' => ThreadStatus::Closed], 'closed');

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('answers the generic server error and touches no sandbox when the cache is down', function () {
    Exceptions::fake();
    Cache::partialMock()->shouldReceive('get')->andThrow(new RuntimeException('cache down'));

    $this->getJson($this->statusPath, $this->headers)->assertStatus(500)
        ->assertJson(['error' => 'server_error', 'message' => 'Yak could not handle this request. Try again.']);

    expect(app(SandboxManager::class)->calls)->toBe([]);
    Queue::assertNothingPushed();
});

it('records preview activity on a heartbeat, at most every 30 seconds', function () {
    $heartbeat = appThreadPath($this->thread, '/preview/heartbeat');

    $this->postJson($heartbeat, [], $this->headers)->assertNoContent();

    $thread = $this->thread->fresh();
    expect($thread->preview_last_request_at->equalTo(now()))->toBeTrue()
        ->and($thread->last_activity_at->equalTo(now()))->toBeTrue();

    $this->travel(10)->seconds();
    $this->postJson($heartbeat, [], $this->headers)->assertNoContent();
    expect($this->thread->fresh()->preview_last_request_at->equalTo(now()->subSeconds(10)))->toBeTrue();

    $this->travel(21)->seconds();
    $this->postJson($heartbeat, [], $this->headers)->assertNoContent();
    expect($this->thread->fresh()->preview_last_request_at->equalTo(now()))->toBeTrue();

    $this->thread->update(['preview_hostname' => null, 'sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null]);
    $this->postJson($heartbeat, [], $this->headers)->assertNoContent();
});

it('answers a heartbeat while the cache is down', function () {
    Exceptions::fake();
    Cache::partialMock()->shouldReceive('add')->with("thread-preview:activity:{$this->thread->id}", true, 30)->andThrow(new RuntimeException('cache down'));

    $this->postJson(appThreadPath($this->thread, '/preview/heartbeat'), [], $this->headers)->assertNoContent();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'cache down');
});
