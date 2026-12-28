<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Jobs\RefreshGitHubKeysJob;
use App\Jobs\StartQueuedRequestsAfterWakeJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    $this->withToken('secret-token');
});

function wakeAddress(Thread $thread): array
{
    return ['address' => SandboxSshAddress::for($thread)];
}

function sandboxOperations(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

it('wakes a paused sandbox, installs keys and answers ready', function () {
    SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))
        ->assertOk()
        ->assertJson(['state' => 'ready', 'container' => $thread->sandbox_container]);

    expect(sandboxOperations())->toBe(['resume', 'exec'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('records once who could open the connection it lets through', function () {
    $keyed = SshKey::factory()->create()->user;
    User::factory()->create();
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready']);
    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready']);

    expect(DB::table('thread_shell_users')->get(['thread_id', 'user_id'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['thread_id' => $thread->id, 'user_id' => $keyed->id]]);
});

it('records nobody while no connection is let through', function () {
    Queue::fake();
    SshKey::factory()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress(Thread::factory()->stopped()->create()))->assertJson(['state' => 'waiting']);

    expect(DB::table('thread_shell_users')->count())->toBe(0);
});

it('lets no connection through when it cannot record who could open it', function () {
    SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'thread_shell_users')) {
            throw new RuntimeException('The database is gone.');
        }
    });

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertServerError()->assertJsonMissingPath('state');
});

it('lets no connection through when a person is deleted before their record is written', function () {
    $keyed = SshKey::factory()->create()->user;
    $thread = Thread::factory()->paused()->create();
    DB::beforeExecuting(function (string $query) use ($keyed): void {
        if (str_contains($query, 'into "thread_shell_users"') || str_contains($query, 'into `thread_shell_users`')) {
            User::query()->whereKey($keyed->id)->delete();
        }
    });

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertServerError()->assertJsonMissingPath('state');
});

it('records the people whose keys this wake wrote, also one who removed the key since', function () {
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();
    Event::listen(function (KeyWritten $event) use ($thread, $key): void {
        if ($event->key === SandboxShellUser::readyCacheKey($thread)) {
            $key->delete();
        }
    });

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready'])->assertJsonMissingPath('shellUserIds');

    expect($key->fresh())->toBeNull()
        ->and(DB::table('thread_shell_users')->pluck('user_id')->all())->toBe([$key->user_id]);
});

it('queues one restart of the thread queue once the sandbox is ready, and none while it waits', function () {
    Queue::fake([StartQueuedRequestsAfterWakeJob::class]);
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready']);

    Queue::assertPushed(StartQueuedRequestsAfterWakeJob::class, fn (StartQueuedRequestsAfterWakeJob $job): bool => $job->threadId === $thread->id);

    Queue::fake([StartQueuedRequestsAfterWakeJob::class]);
    config(['yak.threads.awake_cap' => 1]);
    Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $waiting = Thread::factory()->stopped()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($waiting))->assertJson(['state' => 'waiting']);

    Queue::assertNothingPushed();
});

it('answers waiting at once and queues the wake of a sleeping sandbox', function () {
    Queue::fake();
    $thread = Thread::factory()->stopped()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertOk()->assertJson(['state' => 'waiting', 'message' => 'The sandbox is starting.']);

    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $thread->id);
    expect(sandboxOperations())->toBe([])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('starts a stopped sandbox', function () {
    $thread = Thread::factory()->stopped()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready']);

    expect(sandboxOperations())->toBe(['start', 'exec', 'exec']);
});

it('answers ready for a running sandbox without waking it', function () {
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'ready']);

    expect(sandboxOperations())->toBe(['exec']);
});

it('answers waiting and starts nothing at the awake cap', function () {
    config(['yak.threads.awake_cap' => 1]);
    Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))
        ->assertOk()
        ->assertJson(['state' => 'waiting', 'message' => 'Waiting for a free sandbox.']);

    expect(sandboxOperations())->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('never restores a destroyed sandbox', function () {
    $thread = Thread::factory()->destroyed()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'destroyed']);

    expect(sandboxOperations())->toBe([]);
});

it('answers closed for a closed thread', function () {
    $thread = Thread::factory()->paused()->closed()->create();

    $this->postJson('/internal/ssh/wake', wakeAddress($thread))->assertJson(['state' => 'closed']);

    expect(sandboxOperations())->toBe([]);
});

it('answers no_sandbox for a thread without one, a failed restore or an unknown address', function () {
    $none = Thread::factory()->create();
    $failed = Thread::factory()->paused()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);

    $this->postJson('/internal/ssh/wake', wakeAddress($none))->assertOk()->assertJson(['state' => 'no_sandbox']);
    $this->postJson('/internal/ssh/wake', wakeAddress($failed))->assertOk()->assertJson(['state' => 'no_sandbox']);
    $this->postJson('/internal/ssh/wake', ['address' => '127.30.1.1'])->assertOk()->assertJson(['state' => 'no_sandbox']);
    $this->postJson('/internal/ssh/wake', ['address' => '8.8.8.8'])->assertOk()->assertJson(['state' => 'no_sandbox']);

    expect(sandboxOperations())->toBe([]);
});

it('touches the thread on activity', function () {
    $thread = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);

    $this->postJson('/internal/ssh/activity', wakeAddress($thread))->assertOk()->assertJson(['state' => 'ok']);

    expect($thread->fresh()->last_activity_at->isAfter(now()->subMinute()))->toBeTrue();
});

it('marks the session open on the activity heartbeat', function () {
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/activity', wakeAddress($thread))->assertOk();

    expect(app(ThreadSandbox::class)->hasOpenSession($thread))->toBeTrue();
});

it('answers 410 on activity once the sandbox is no longer reachable', function (Closure $makeThread) {
    $thread = $makeThread();
    $before = $thread->fresh()->last_activity_at;

    $this->postJson('/internal/ssh/activity', wakeAddress($thread))->assertStatus(410)->assertExactJson(['state' => 'gone']);

    expect($thread->fresh()->last_activity_at?->toIso8601String())->toBe($before?->toIso8601String());
})->with([
    'destroyed' => fn () => Thread::factory()->destroyed()->create(['last_activity_at' => now()->subHour()]),
    'no sandbox' => fn () => Thread::factory()->create(['last_activity_at' => now()->subHour()]),
    'closed' => fn () => Thread::factory()->paused()->closed()->create(['last_activity_at' => now()->subHour()]),
    'device owned' => fn () => Thread::factory()->paused()->ownedByDevice()->create(['last_activity_at' => now()->subHour()]),
]);

it('answers 410 on activity for an unknown address', function () {
    $this->postJson('/internal/ssh/activity', ['address' => '127.30.1.1'])->assertStatus(410)->assertExactJson(['state' => 'gone']);
    $this->postJson('/internal/ssh/activity', ['address' => '8.8.8.8'])->assertStatus(410);
});

it('lists a listener per live or stopped sandbox of a yak-owned thread', function () {
    $paused = Thread::factory()->paused()->create();
    $stopped = Thread::factory()->stopped()->create();
    Thread::factory()->destroyed()->create();
    Thread::factory()->create();
    Thread::factory()->paused()->ownedByDevice()->create();

    $response = $this->getJson('/internal/ssh/listeners')->assertOk();

    expect($response->json('listeners'))->toBe([
        ['address' => SandboxSshAddress::for($paused), 'port' => 22],
        ['address' => SandboxSshAddress::for($stopped), 'port' => 22],
    ]);
});

it('returns key lines for an authorised key and none for an unknown one', function () {
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint])
        ->assertOk()
        ->assertJsonPath('lines.0', 'restrict,port-forwarding,permitopen="' . SandboxSshAddress::for($thread) . ':22" ' . $key->public_key);
    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => 'SHA256:nope'])->assertOk()->assertExactJson(['lines' => []]);
    $this->postJson('/internal/ssh/authorized-keys', [])->assertUnprocessable();
});

it('answers the jump host from the keys on file and queues the GitHub refresh', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $key = SshKey::factory()->create();

    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint])->assertOk();

    Queue::assertPushed(RefreshGitHubKeysJob::class, fn (RefreshGitHubKeysJob $job): bool => $job->userId === $key->user_id);
});

it('returns no lines once the owner lost the right to drive', function () {
    $owner = User::factory()->create();
    $key = SshKey::factory()->forUser($owner)->create();
    $thread = Thread::factory()->paused()->create();

    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint])->assertJsonCount(1, 'lines');

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint])->assertExactJson(['lines' => []]);
});

it('never puts private key material in a response', function () {
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();

    $bodies = [
        $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint])->getContent(),
        $this->getJson('/internal/ssh/listeners')->getContent(),
        $this->postJson('/internal/ssh/wake', wakeAddress($thread))->getContent(),
    ];

    foreach ($bodies as $body) {
        expect($body)->not->toContain('PRIVATE KEY')->not->toContain('placeholder');
    }
});

it('requires the internal token on every endpoint', function () {
    $this->withToken('wrong');

    $this->getJson('/internal/ssh/listeners')->assertUnauthorized();
    $this->postJson('/internal/ssh/wake', ['address' => '127.16.0.1'])->assertUnauthorized();
    $this->postJson('/internal/ssh/activity', ['address' => '127.16.0.1'])->assertUnauthorized();
    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => 'x'])->assertUnauthorized();
});
