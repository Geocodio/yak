<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadSharing;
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

it('leaves a sandbox that is not running alone', function () {
    [, , $thread] = sharedKeyThread();
    $thread->update(['sandbox_state' => ThreadSandboxState::Stopped]);

    (new SyncSandboxKeysJob($thread->fresh()))->handle(app(SandboxAuthorizedKeys::class));

    expect(app(SandboxManager::class)->calls)->toBe([]);
});
