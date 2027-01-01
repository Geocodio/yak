<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Http\Middleware\VerifySshInternalToken;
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
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

beforeEach(function () {
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    $this->withToken('secret-token');
});

/** @return list<string> */
function internalSshOperations(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

function internalSshWake(Thread $thread)
{
    return test()->postJson('/internal/ssh/wake', ['address' => SandboxSshAddress::for($thread)]);
}

it('refuses every internal ssh endpoint without the right token', function (string $method, string $path) {
    $this->withToken('nope')->json($method, "/internal/ssh/{$path}")->assertUnauthorized();
    $this->withoutToken()->json($method, "/internal/ssh/{$path}")->assertUnauthorized();
})->with([
    ['GET', 'listeners'],
    ['POST', 'wake'],
    ['POST', 'activity'],
    ['POST', 'authorized-keys'],
    ['POST', 'terminal/redeem'],
    ['POST', 'terminal/check'],
]);

it('refuses every token when none is configured', function () {
    config()->set('yak.ssh.internal_token', '');

    $this->withToken('')->getJson('/internal/ssh/listeners')->assertUnauthorized();
    $this->withToken('secret-token')->getJson('/internal/ssh/listeners')->assertUnauthorized();
    // The other host helpers ask for the same check by its alias.
    expect(app('router')->getMiddleware()['ssh-internal-token'])->toBe(VerifySshInternalToken::class);
});

it('resumes a paused sandbox, installs the keys, restarts the thread queue and answers ready', function () {
    Queue::fake([StartQueuedRequestsAfterWakeJob::class]);
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();

    internalSshWake($thread)->assertOk()->assertExactJson(['state' => 'ready', 'container' => $thread->sandbox_container, 'address' => null, 'message' => null]);

    expect(internalSshOperations())->toBe(['resume', 'exec'])
        ->and(sshAreaLastStdin())->toContain($key->public_key)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
    Queue::assertPushed(StartQueuedRequestsAfterWakeJob::class, fn (StartQueuedRequestsAfterWakeJob $job): bool => $job->threadId === $thread->id);
});

it('starts a stopped sandbox and leaves a running one as it is', function () {
    internalSshWake(Thread::factory()->stopped()->create())->assertJson(['state' => 'ready']);
    expect(internalSshOperations())->toBe(['start', 'exec', 'exec']);

    app(SandboxManager::class)->calls = [];
    internalSshWake(Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]))->assertJson(['state' => 'ready']);
    expect(internalSshOperations())->toBe(['exec']);
});

it('answers waiting at once and queues the wake of a sleeping sandbox', function () {
    Queue::fake();
    $thread = Thread::factory()->stopped()->create();

    internalSshWake($thread)->assertOk()->assertJson(['state' => 'waiting', 'message' => 'The sandbox is starting.']);

    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $thread->id);
    Queue::assertNotPushed(StartQueuedRequestsAfterWakeJob::class);
    expect(internalSshOperations())->toBe([])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('waits for a free sandbox at the awake cap and starts nothing', function () {
    config(['yak.threads.awake_cap' => 1]);
    Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create();

    internalSshWake($thread)->assertOk()->assertJson(['state' => 'waiting', 'message' => 'Waiting for a free sandbox.']);

    expect(internalSshOperations())->toBe([])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('wakes nothing for a thread that cannot have a shell', function (Closure $make, string $state) {
    internalSshWake($make())->assertOk()->assertJson(['state' => $state]);

    expect(internalSshOperations())->toBe([]);
})->with([
    'destroyed' => [fn () => Thread::factory()->destroyed()->create(), 'destroyed'],
    'closed' => [fn () => Thread::factory()->paused()->closed()->create(), 'closed'],
    'on a computer' => [fn () => Thread::factory()->paused()->ownedByDevice()->create(), 'no_sandbox'],
    'no sandbox' => [fn () => Thread::factory()->create(), 'no_sandbox'],
    'failed restore' => [fn () => Thread::factory()->paused()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]), 'no_sandbox'],
]);

it('knows no sandbox at an unknown address', function (string $address) {
    $this->postJson('/internal/ssh/wake', ['address' => $address])->assertOk()->assertJson(['state' => 'no_sandbox']);
    $this->postJson('/internal/ssh/activity', ['address' => $address])->assertStatus(410)->assertExactJson(['state' => 'gone']);
})->with(['127.30.1.1', '8.8.8.8']);

it('records activity on the thread and marks the session open', function () {
    $thread = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);

    $this->postJson('/internal/ssh/activity', ['address' => SandboxSshAddress::for($thread)])->assertOk()->assertJson(['state' => 'ok']);

    expect($thread->fresh()->last_activity_at->isAfter(now()->subMinute()))->toBeTrue()
        ->and(app(ThreadSandbox::class)->hasOpenSession($thread))->toBeTrue();
});

it('tells the daemon to drop a session once the sandbox is no longer reachable', function (Closure $make) {
    $thread = $make();
    $before = $thread->fresh()->last_activity_at;

    $this->postJson('/internal/ssh/activity', ['address' => SandboxSshAddress::for($thread)])->assertStatus(410)->assertExactJson(['state' => 'gone']);

    expect($thread->fresh()->last_activity_at?->timestamp)->toBe($before?->timestamp);
})->with([
    'destroyed' => fn () => Thread::factory()->destroyed()->create(['last_activity_at' => now()->subHour()]),
    'no sandbox' => fn () => Thread::factory()->create(['last_activity_at' => now()->subHour()]),
    'closed' => fn () => Thread::factory()->paused()->closed()->create(['last_activity_at' => now()->subHour()]),
    'on a computer' => fn () => Thread::factory()->paused()->ownedByDevice()->create(['last_activity_at' => now()->subHour()]),
]);

it('lists a listener for each live or stopped sandbox of a thread on Yak', function () {
    $paused = Thread::factory()->paused()->create();
    $stopped = Thread::factory()->stopped()->create();
    Thread::factory()->destroyed()->create();
    Thread::factory()->create();
    Thread::factory()->paused()->ownedByDevice()->create();

    $this->getJson('/internal/ssh/listeners')->assertOk()->assertExactJson(['listeners' => [
        ['address' => SandboxSshAddress::for($paused), 'port' => 22],
        ['address' => SandboxSshAddress::for($stopped), 'port' => 22],
    ]]);
});

it('answers the jump host from the keys on file, only while the person may drive, and queues the GitHub refresh', function () {
    Queue::fake();
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();
    $ask = fn () => $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => $key->fingerprint]);

    $ask()->assertOk()->assertExactJson(['lines' => ['restrict,port-forwarding,permitopen="' . SandboxSshAddress::for($thread) . ':22" ' . $key->public_key]]);
    Queue::assertPushed(RefreshGitHubKeysJob::class, fn (RefreshGitHubKeysJob $job): bool => $job->userId === $key->user_id);

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    $ask()->assertExactJson(['lines' => []]);

    $this->postJson('/internal/ssh/authorized-keys', ['fingerprint' => 'SHA256:nope'])->assertOk()->assertExactJson(['lines' => []]);
    $this->postJson('/internal/ssh/authorized-keys', [])->assertUnprocessable();
});

it('records once who could open the connection it lets through', function () {
    $keyed = SshKey::factory()->create()->user;
    User::factory()->create();
    $thread = Thread::factory()->paused()->create();

    internalSshWake($thread)->assertJson(['state' => 'ready']);
    internalSshWake($thread)->assertJson(['state' => 'ready']);

    expect(DB::table('thread_shell_users')->get(['thread_id', 'user_id'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['thread_id' => $thread->id, 'user_id' => $keyed->id]]);
});

it('records nobody while no connection is let through', function () {
    Queue::fake();
    SshKey::factory()->create();

    internalSshWake(Thread::factory()->stopped()->create())->assertJson(['state' => 'waiting']);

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

    internalSshWake($thread)->assertServerError()->assertJsonMissingPath('state');
});

it('lets no connection through when a person is deleted before their record is written', function () {
    $keyed = SshKey::factory()->create()->user;
    $thread = Thread::factory()->paused()->create();
    DB::beforeExecuting(function (string $query) use ($keyed): void {
        if (str_contains($query, 'into "thread_shell_users"') || str_contains($query, 'into `thread_shell_users`')) {
            User::query()->whereKey($keyed->id)->delete();
        }
    });

    internalSshWake($thread)->assertServerError()->assertJsonMissingPath('state');
});

it('records the people whose keys this wake wrote, also one who removed the key since', function () {
    $key = SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();
    Event::listen(function (KeyWritten $event) use ($thread, $key): void {
        if ($event->key === SandboxShellUser::readyCacheKey($thread)) {
            $key->delete();
        }
    });

    internalSshWake($thread)->assertJson(['state' => 'ready'])->assertJsonMissingPath('shellUserIds');

    expect($key->fresh())->toBeNull()
        ->and(DB::table('thread_shell_users')->pluck('user_id')->all())->toBe([$key->user_id]);
});
