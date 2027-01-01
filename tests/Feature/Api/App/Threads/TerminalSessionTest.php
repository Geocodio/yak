<?php

use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\User;
use App\Services\Threads\SandboxCapacity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    shellsReadyForNewThreads();
    $this->travelTo(CarbonImmutable::parse('2026-11-16 10:14:00'));
    config([
        'app.url' => 'https://yak.example.test',
        'yak.ssh.terminal_ws_url' => 'wss://yak.example.test/terminal/ws',
        'yak.ssh.internal_token' => 'secret-token',
        'yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0',
    ]);
    $user = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($user, ['repo' => 'example/api', 'sandbox_container' => 'yak-thread-7', 'sandbox_state' => ThreadSandboxState::Running]);
    $this->headers = phoneHeadersFor($user);
    $this->open = fn (?string $origin = 'https://yak.example.test', array $body = []) => $this->postJson(
        appThreadPath($this->thread, '/terminal-sessions'),
        $body,
        $origin === null ? $this->headers : [...$this->headers, 'Origin' => $origin],
    );
});

/** Makes the capacity check name this limit for every thread. */
function phoneTerminalLimit(EvictionReason $reason): void
{
    test()->mock(SandboxCapacity::class)->shouldReceive('needsEviction')->andReturn($reason);
}

it('opens a shell with a token that redeems once, ignoring unknown fields', function () {
    $response = ($this->open)(body: ['session' => 'main', 'x' => 1])->assertOk();
    $token = $response->json('token');

    expect($response->json('url'))->toBe('wss://yak.example.test/terminal/ws?token=' . $token)
        ->and($response->json('expires_at'))->toBe(now()->addSeconds(60)->toIso8601String());
    ContractFixture::assertMatches('app', 'thread-terminal-session', $response->json(), ['url', 'token', 'expires_at']);

    $redeem = fn () => $this->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('k', 32)),
        'origin' => 'https://yak.example.test',
    ]);
    $redeem()->assertOk();
    $redeem()->assertForbidden();
});

it('says why there is no shell', function () {
    Queue::fake();
    $refused = fn (int $status, string $code, string $message, ?string $origin = 'https://yak.example.test') => ($this->open)($origin)
        ->assertStatus($status)->assertExactJson(['error' => $code, 'message' => $message]);

    $refused(403, 'origin_not_allowed', 'This Yak does not accept terminal connections from this app.', null);
    $refused(403, 'origin_not_allowed', 'This Yak does not accept terminal connections from this app.', 'https://other.example.test');

    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $destroyed = $refused(409, 'sandbox_destroyed', 'The sandbox was removed. Restore it to open a shell.');
    ContractFixture::assertMatches('app', 'error-sandbox-destroyed', $destroyed->json());

    $this->thread->update(['sandbox_state' => ThreadSandboxState::None]);
    $refused(409, 'no_sandbox', 'This thread has no sandbox yet.');

    $this->thread->update(['owner_side' => ThreadOwnerSide::Device]);
    $refused(409, 'thread_owned_by_device', 'This thread runs on a computer.');

    $this->thread->update(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    $refused(409, 'thread_closed', 'This thread is closed.');

    Queue::assertNotPushed(WakeThreadSandboxJob::class);
});

it('asks the phone to wait for a slot and queues the wake', function () {
    Queue::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);
    phoneTerminalLimit(EvictionReason::GlobalCap);

    $response = ($this->open)()->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'global_cap', 'restoring' => false]);

    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $this->thread->id);
    ContractFixture::assertMatches('app', 'thread-terminal-session-waiting', $response->json());
});

it('tells the phone a full automation share as the slot limit it knows', function () {
    Queue::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);
    phoneTerminalLimit(EvictionReason::AutomationShare);

    ($this->open)()->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'global_cap', 'restoring' => false]);
});

it('answers a failed restore as blocked and wakes nothing', function (ThreadSandboxState $state) {
    Queue::fake();
    $this->thread->update(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    ($this->open)()->assertStatus(409)->assertExactJson([
        'error' => 'thread_blocked',
        'message' => 'The sandbox could not be restored.',
        'details' => ['reason' => 'restore_failed'],
    ]);

    Queue::assertNotPushed(WakeThreadSandboxJob::class);
})->with([ThreadSandboxState::Destroyed, ThreadSandboxState::Running]);

it('waits while Restore runs, naming the slot it waits for', function () {
    Queue::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    phoneTerminalLimit(EvictionReason::GlobalCap);

    $this->postJson(appThreadPath($this->thread, '/restore/retry'), [], $this->headers)->assertOk();
    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    ($this->open)()->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => null, 'restoring' => true]);

    $this->thread->refresh()->update(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]);
    ($this->open)()->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'global_cap', 'restoring' => true]);
});

it('says at once that the server of the sandbox does not answer', function () {
    [$thread, $user] = appTerminalThread(['sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Stopped]);

    openAppTerminal($thread, $user)->assertStatus(503)
        ->assertExactJson(['error' => 'server_unreachable', 'message' => 'The server of this sandbox does not answer. Try again in a minute.']);
});
