<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Exceptions\ShellNotReady;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Connection;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshPublicKey;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalSessions;
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSharing;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

function authorizedKeysThread(array $state = []): Thread
{
    return Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, ...$state]);
}

/** A running private thread shared with one guest. */
function authorizedKeysSharedThread(): array
{
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = authorizedKeysThread(['visibility' => 'private', 'owner_user_id' => $owner->id]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    return [$owner, $guest, $thread];
}

function authorizedKeysShortLived(): SshPublicKey
{
    return SshPublicKey::parse(sshAreaKeyLine());
}

it('writes only the keys of people who may drive a private thread', function () {
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $ownerKey = SshKey::factory()->forUser($owner)->create();
    $guestKey = SshKey::factory()->forUser($guest)->create();
    $strangerKey = SshKey::factory()->create();

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(sshAreaExecs()[0]['command'])->toBe(SandboxShellUser::keysCommand())
        ->and(sshAreaExecs()[0]['command'][2])->toContain(base64_encode(SandboxShellUser::keysScript()))
        ->and(sshAreaLastStdin())
        ->toContain(SandboxShellUser::nameFor($owner) . " restrict,pty,agent-forwarding {$ownerKey->public_key}\n")
        ->toContain(SandboxShellUser::nameFor($guest) . " restrict,pty,agent-forwarding {$guestKey->public_key}\n")
        ->not->toContain($strangerKey->public_key);
});

it('writes a terminal key without agent forwarding, until it expires or is removed', function () {
    $thread = authorizedKeysThread();
    $person = User::factory()->create();
    $key = authorizedKeysShortLived();
    $removed = authorizedKeysShortLived();
    $keys = app(SandboxAuthorizedKeys::class);

    $keys->addEphemeral($thread, $key, 900, $person->id);
    $keys->addEphemeral($thread, $removed, 900, $person->id);
    expect(sshAreaLastStdin())->toContain(SandboxShellUser::nameFor($person) . " restrict,pty {$key->line()}");

    $keys->removeEphemeral($thread, $removed->fingerprint);
    expect(sshAreaLastStdin())->toContain($key->line())->not->toContain($removed->line());

    $this->travel(901)->seconds();
    $keys->sync($thread);
    expect(sshAreaLastStdin())->not->toContain($key->line());
});

it('keeps a terminal key only for a person who can still drive the thread', function () {
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $removedPerson = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $removedPerson->id]);
    [$ownerKey, $guestKey, $removedKey] = [authorizedKeysShortLived(), authorizedKeysShortLived(), authorizedKeysShortLived()];
    $keys = app(SandboxAuthorizedKeys::class);
    $keys->addEphemeral($thread, $ownerKey, 900, $owner->id);
    $keys->addEphemeral($thread, $guestKey, 900, $guest->id);
    $keys->addEphemeral($thread, $removedKey, 900, $removedPerson->id);
    expect(sshAreaLastStdin())->toContain($removedKey->line());

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$guest->id]);
    $keys->sync($thread);

    expect(sshAreaLastStdin())->toContain($ownerKey->line())->toContain($guestKey->line())->not->toContain($removedKey->line());
});

it('drops a terminal key stored without a person, since it has no shell user to go to', function () {
    $thread = authorizedKeysThread();
    $key = authorizedKeysShortLived();
    Cache::put("ssh:ephemeral:{$thread->id}", [$key->fingerprint => ['line' => $key->line(), 'expires_at' => now()->addMinutes(15)->getTimestamp(), 'user_id' => null]], 3600);

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(sshAreaLastStdin())->not->toContain($key->line());
});

it('sweeps expired terminal keys once, from running sandboxes only', function () {
    $running = authorizedKeysThread();
    $paused = Thread::factory()->paused()->create();
    $keys = app(SandboxAuthorizedKeys::class);
    $keys->addEphemeral($running, authorizedKeysShortLived(), 60, User::factory()->create()->id);
    $keys->addEphemeral($paused, authorizedKeysShortLived(), 60, User::factory()->create()->id);
    app(SandboxManager::class)->calls = [];

    $this->travel(120)->seconds();
    $this->artisan('yak:ssh-sweep')->assertSuccessful();
    expect(array_column(sshAreaExecs(), 'threadId'))->toBe([$running->id]);

    app(SandboxManager::class)->calls = [];
    $keys->sweep();
    expect(sshAreaExecs())->toBe([]);
});

it('goes on sweeping the other sandboxes when one cannot be written, and tries that one again', function () {
    Queue::fake();
    $failing = authorizedKeysThread();
    $other = authorizedKeysThread();
    $keys = app(SandboxAuthorizedKeys::class);
    $keys->addEphemeral($failing, authorizedKeysShortLived(), 60, User::factory()->create()->id);
    $keys->addEphemeral($other, authorizedKeysShortLived(), 60, User::factory()->create()->id);
    app(SandboxManager::class)->calls = [];
    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));

    $this->travel(120)->seconds();
    $keys->sweep();
    expect(array_column(sshAreaExecs(), 'threadId'))->toBe([$failing->id, $other->id]);

    app(SandboxManager::class)->calls = [];
    $keys->sweep();
    expect(array_column(sshAreaExecs(), 'threadId'))->toBe([$failing->id]);
});

it('fails loudly when the write fails', function () {
    app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: 'disk full', exitCode: 1));

    app(SandboxAuthorizedKeys::class)->sync(authorizedKeysThread());
})->throws(RuntimeException::class, 'disk full');

it('asks for the sandbox to be prepared and keeps no terminal key when the keys cannot be written yet', function () {
    Queue::fake();
    $thread = authorizedKeysThread();
    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));
    $key = authorizedKeysShortLived();
    $keys = app(SandboxAuthorizedKeys::class);

    expect(fn () => $keys->addEphemeral($thread, $key, 60, User::factory()->create()->id))->toThrow(ShellNotReady::class, 'being prepared');
    Queue::assertPushed(PrepareShellUserJob::class, fn (PrepareShellUserJob $job): bool => $job->threadId === $thread->id);

    $keys->sync($thread);
    expect(sshAreaLastStdin())->not->toContain($key->line());
});

it('answers waiting while the sandbox is being prepared, over ssh and for the terminal', function () {
    config()->set('app.url', 'https://yak.example.test');
    Queue::fake();
    $thread = authorizedKeysThread();

    $terminal = app(TerminalSessions::class)->open(User::factory()->create(), $thread, 'https://yak.example.test');
    expect($terminal->outcome)->toBe(TerminalSessionResult::WAITING);
    Queue::assertPushed(PrepareShellUserJob::class);

    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));
    $wake = app(SshWake::class)->handle($thread);
    expect($wake->state)->toBe('waiting')->and($wake->message)->toBe('The sandbox is being prepared.');
});

it('queues a key sync for the thread and its sub-threads when the people it is shared with change', function (ThreadShareMode $mode) {
    Queue::fake();
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $child = Thread::factory()->child($thread)->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $added = User::factory()->create();

    app(ThreadSharing::class)->apply($thread, $owner, $mode, $mode === ThreadShareMode::People ? [$guest->id, $added->id] : []);

    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($thread));
    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($child));
})->with([
    'a person added' => [ThreadShareMode::People],
    'a person removed' => [ThreadShareMode::OnlyMe],
]);

it('keeps the saved sharing change when the key sync cannot be queued', function () {
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue is down'));

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    expect(ThreadShare::query()->where('thread_id', $thread->id)->exists())->toBeFalse();
});

it('rewrites the sandbox without the key of a removed person', function () {
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $guestKey = SshKey::factory()->forUser($guest)->create();
    Queue::fake();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    (new SyncSandboxKeysJob($thread))->handle(app(SandboxAuthorizedKeys::class));

    expect(sshAreaLastStdin())->not->toContain($guestKey->public_key);
});

it('rewrites the keys even when GitHub is away', function () {
    $thread = authorizedKeysThread();
    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('renew')->once()->andThrow(new RuntimeException('GitHub is away'));
    $keys = $this->mock(SandboxAuthorizedKeys::class);
    $keys->shouldReceive('sync')->once();

    expect(fn () => (new SyncSandboxKeysJob($thread))->handle($keys))->toThrow(RuntimeException::class);
});

it('leaves a sandbox that is not running alone', function () {
    $thread = Thread::factory()->stopped()->create();

    (new SyncSandboxKeysJob($thread))->handle(app(SandboxAuthorizedKeys::class));

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('queues the key sync for after the commit when a sensitive connection makes the thread private', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $thread = authorizedKeysThread(['owner_user_id' => $owner->id]);

    expect(app(ConnectionSensitivity::class)->guard($thread, Connection::factory()->sensitive()->create(), $owner))->toBeNull();

    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($thread) && $job->afterCommit === true);
});

it('refuses the unredeemed terminal token of a removed person', function () {
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    [$owner, $guest, $thread] = authorizedKeysSharedThread();
    $token = app(TerminalTokens::class)->issue($guest, $thread, 'https://yak.example.test');
    Queue::fake();

    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::OnlyMe);

    $this->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => sshAreaKeyLine(),
        'origin' => 'https://yak.example.test',
    ])->assertForbidden();
});
