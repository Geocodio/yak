<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Connection;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SshPublicKey;
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSharing;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

function sharedKeyThread(): array
{
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->paused()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($thread)->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);

    return [$owner, $guest, $thread, $child];
}

it('writes the keys of the owner and of the people a private thread is shared with', function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    $ownerKey = SshKey::factory()->forUser($owner)->create();
    $guestKey = SshKey::factory()->forUser($guest)->create();
    $strangerKey = SshKey::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    app(SandboxAuthorizedKeys::class)->sync($thread);

    $calls = array_values(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'));
    $content = (string) end($calls)['arguments']['stdin'];

    expect($content)->toContain($ownerKey->public_key)->toContain($guestKey->public_key)->not->toContain($strangerKey->public_key);
});

it('adding a person to a private thread re-syncs the sandbox keys', function () {
    Queue::fake();
    [$owner, $guest, $thread, $child] = sharedKeyThread();

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$guest->id]);

    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($thread));
    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($child));
});

it('keeps the saved sharing change when the key sync cannot be queued', function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue is down'));

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$guest->id]);

    expect(ThreadShare::query()->where('thread_id', $thread->id)->where('user_id', $guest->id)->exists())->toBeTrue();
});

it('removing a person from a private thread re-syncs the sandbox keys', function () {
    Queue::fake();
    [$owner, $guest, $thread] = sharedKeyThread();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($thread));
});

it('rewrites the sandbox without the key of a person who was removed', function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    $guestKey = SshKey::factory()->forUser($guest)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    (new SyncSandboxKeysJob($thread))->handle(app(SandboxAuthorizedKeys::class));

    $calls = array_values(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'));

    expect((string) end($calls)['arguments']['stdin'])->not->toContain($guestKey->public_key);
});

it('a person who was removed loses the key also when GitHub is away', function () {
    [, , $thread] = sharedKeyThread();
    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('renew')->once()->andThrow(new RuntimeException('GitHub is away'));
    $keys = $this->mock(SandboxAuthorizedKeys::class);
    $keys->shouldReceive('sync')->once();

    expect(fn () => (new SyncSandboxKeysJob($thread))->handle($keys))->toThrow(RuntimeException::class);
});

it('a connection that makes the thread private changes the keys only after the commit', function () {
    Queue::fake();
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_state' => ThreadSandboxState::Running]);

    expect(app(ConnectionSensitivity::class)->guard($thread, Connection::factory()->sensitive()->create(), $owner))->toBeNull();

    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($thread) && $job->afterCommit === true);
});

it('leaves a sandbox that is not running alone', function () {
    [, , $thread] = sharedKeyThread();
    $thread->update(['sandbox_state' => ThreadSandboxState::Stopped]);

    (new SyncSandboxKeysJob($thread->fresh()))->handle(app(SandboxAuthorizedKeys::class));

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

function lastWrittenKeys(): string
{
    $calls = array_values(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'));

    return (string) end($calls)['arguments']['stdin'];
}

function shortLivedKey(): SshPublicKey
{
    return SshPublicKey::parse('ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32)));
}

it("a removed person's short-lived key is dropped at the next sync", function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $key = shortLivedKey();
    app(SandboxAuthorizedKeys::class)->addEphemeral($thread, $key, 900, $guest->id);
    expect(lastWrittenKeys())->toContain($key->line());

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);
    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(lastWrittenKeys())->not->toContain($key->line());
});

it('a person who can still drive keeps their short-lived key', function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    $other = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $other->id]);
    $key = shortLivedKey();
    app(SandboxAuthorizedKeys::class)->addEphemeral($thread, $key, 900, $guest->id);

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$guest->id]);
    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(lastWrittenKeys())->toContain($key->line());
});

it("the owner's short-lived key survives a sharing change", function () {
    [$owner, $guest, $thread] = sharedKeyThread();
    $key = shortLivedKey();
    app(SandboxAuthorizedKeys::class)->addEphemeral($thread, $key, 900, $owner->id);

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$guest->id]);
    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(lastWrittenKeys())->toContain($key->line());
});

it('drops a short-lived key stored without a person, since it has no shell user to go to', function () {
    [, , $thread] = sharedKeyThread();
    $key = shortLivedKey();
    Cache::put("ssh:ephemeral:{$thread->id}", [$key->fingerprint => ['line' => $key->line(), 'expires_at' => now()->addMinutes(15)->getTimestamp(), 'user_id' => null]], 3600);

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(lastWrittenKeys())->not->toContain($key->line());
});

it("refuses a removed person's unredeemed terminal token", function () {
    config()->set('app.url', 'https://yak.example.test');
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    [$owner, $guest, $thread] = sharedKeyThread();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $token = app(TerminalTokens::class)->issue($guest, $thread, 'https://yak.example.test');

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    $this->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => shortLivedKey()->line(),
        'origin' => 'https://yak.example.test',
    ])->assertForbidden();
});
