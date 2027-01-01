<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\SshKey;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshAccess;
use App\Services\Ssh\TerminalSessions;
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

const SSH_TERMINAL_ORIGIN = 'https://yak.example.test';

beforeEach(function () {
    shellsReadyForNewThreads();
    config()->set('app.url', SSH_TERMINAL_ORIGIN);
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    config()->set('yak.ssh.terminal_ws_url', 'wss://yak.example.test/terminal/ws');
});

function terminalPost(User $user, string $publicId, string $origin = SSH_TERMINAL_ORIGIN)
{
    return test()->actingAs($user)->withHeader('Origin', $origin)->postJson("/threads/{$publicId}/terminal-sessions");
}

function terminalRedeem(string $token, ?string $publicKey = null, string $origin = SSH_TERMINAL_ORIGIN)
{
    return test()->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => $publicKey ?? sshAreaKeyLine(),
        'origin' => $origin,
    ]);
}

function terminalCheck(int $threadId, int $userId)
{
    return test()->withToken('secret-token')->postJson('/internal/ssh/terminal/check', ['thread_id' => $threadId, 'user_id' => $userId]);
}

/** A token as a shell open issues it, without the request. */
function terminalToken(?Thread $thread = null, ?User $user = null): string
{
    return app(TerminalTokens::class)->issue($user ?? User::factory()->create(), $thread ?? Thread::factory()->paused()->create(), SSH_TERMINAL_ORIGIN);
}

function terminalOpen(Thread $thread, bool $restoresInline = true, ?User $user = null): TerminalSessionResult
{
    return app(TerminalSessions::class)->open($user ?? User::factory()->create(), $thread, SSH_TERMINAL_ORIGIN, $restoresInline);
}

function terminalEviction(?EvictionReason $reason): void
{
    $capacity = Mockery::mock(SandboxCapacity::class);
    $capacity->shouldReceive('needsEviction')->andReturn($reason);
    app()->instance(SandboxCapacity::class, $capacity);
}

it('issues a token that redeems once, keeps only its hash and wakes the sandbox', function () {
    Http::fake();
    $thread = Thread::factory()->paused()->create();

    $response = terminalPost(User::factory()->create(), $thread->public_id)->assertOk();

    $token = $response->json('token');
    expect($token)->toBeString()->not->toBeEmpty()
        ->and($response->json('url'))->toBe('wss://yak.example.test/terminal/ws?token=' . $token)
        ->and($response->json('expires_at'))->toBeString()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(Cache::get('ssh:terminal-token:' . $token))->toBeNull()
        ->and(Cache::get('ssh:terminal-token:' . hash('sha256', $token)))->toBeArray()
        ->and(app(TerminalTokens::class)->redeem($token, SSH_TERMINAL_ORIGIN))->not->toBeNull()
        ->and(app(TerminalTokens::class)->redeem($token, SSH_TERMINAL_ORIGIN))->toBeNull();
});

it('lets a person a private thread is shared with open a terminal', function () {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->paused()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);

    terminalPost($viewer, $thread->public_id)->assertOk();
});

it('answers a hidden private thread exactly like a missing one, without asking GitHub', function () {
    Http::fake();
    $other = User::factory()->create(['github_id' => 12345]);
    $admin = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);
    $thread = Thread::factory()->paused()->private()->create();

    $missing = terminalPost($other, 'zzzzzzzz')->assertNotFound();

    foreach ([$other, $admin] as $person) {
        $hidden = terminalPost($person, $thread->public_id)->assertNotFound();
        expect($hidden->json('message'))->toBe($missing->json('message'));
    }
    Http::assertNothingSent();
});

it('answers 409 with the code for a thread that has no shell', function (Closure $make, string $error) {
    terminalPost(User::factory()->create(), $make()->public_id)->assertStatus(409)->assertExactJson(['error' => $error]);
})->with([
    'closed' => [fn () => Thread::factory()->paused()->closed()->create(), 'thread_closed'],
    'on a computer' => [fn () => Thread::factory()->paused()->ownedByDevice()->create(), 'thread_owned_by_device'],
    'destroyed' => [fn () => Thread::factory()->destroyed()->create(), 'sandbox_destroyed'],
    'no sandbox' => [fn () => Thread::factory()->create(), 'no_sandbox'],
]);

it('refuses a request from an origin that is not allowed', function () {
    $thread = Thread::factory()->paused()->create();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson("/threads/{$thread->public_id}/terminal-sessions")->assertForbidden();
    terminalPost($user, $thread->public_id, 'https://evil.example.test')->assertForbidden()->assertExactJson(['error' => 'origin_not_allowed']);

    config(['yak.ssh.terminal_allowed_origins' => ['https://alt.example.test']]);
    terminalPost($user, $thread->public_id, 'https://alt.example.test')->assertOk();
});

it('answers 202 waiting when no sandbox slot is free', function () {
    config(['yak.threads.awake_cap' => 1]);
    Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create();

    terminalPost(User::factory()->create(), $thread->public_id)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'global_cap', 'restoring' => false]);
});

it('names the per person share as the limit when the owner is at their share', function () {
    config(['yak.threads.person_awake_cap' => 1]);
    $user = User::factory()->create();
    Thread::factory()->paused()->create(['owner_user_id' => $user->id, 'sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create(['owner_user_id' => $user->id]);
    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    terminalPost($user, $thread->public_id)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'person_share', 'restoring' => false]);
});

it('tells the web a queued restore is running', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now()]);

    terminalPost(User::factory()->create(), $thread->public_id)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => null, 'restoring' => true]);
});

it('refuses a shell with the code of the reason', function (string $code, Closure $make, string $origin) {
    $result = app(TerminalSessions::class)->open(User::factory()->create(), $make(), $origin);

    expect($result->outcome)->toBe(TerminalSessionResult::REFUSED)->and($result->refusal)->toBe($code);
})->with([
    'foreign origin' => ['origin_not_allowed', fn () => Thread::factory()->paused()->create(), 'https://other.example.test'],
    'private thread of another' => ['not_found', fn () => Thread::factory()->paused()->private()->create(), SSH_TERMINAL_ORIGIN],
    'closed' => ['thread_closed', fn () => Thread::factory()->paused()->closed()->create(), SSH_TERMINAL_ORIGIN],
    'on a computer' => ['thread_owned_by_device', fn () => Thread::factory()->ownedByDevice()->create(), SSH_TERMINAL_ORIGIN],
    'destroyed' => ['sandbox_destroyed', fn () => Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed]), SSH_TERMINAL_ORIGIN],
    'no sandbox' => ['no_sandbox', fn () => Thread::factory()->create(['sandbox_state' => ThreadSandboxState::None]), SSH_TERMINAL_ORIGIN],
    'restore asked too long ago' => ['sandbox_destroyed', fn () => Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now()->subMinutes(31)]), SSH_TERMINAL_ORIGIN],
]);

it('waits while a restore is queued', function (ThreadSandboxState $state, ?ThreadBlockReason $reason) {
    $thread = Thread::factory()->create(['sandbox_state' => $state, 'blocked_reason' => $reason, 'restore_requested_at' => now()]);

    $result = terminalOpen($thread, restoresInline: false);

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->limit)->toBeNull()->and($result->restoring)->toBeTrue();
})->with([
    'destroyed' => [ThreadSandboxState::Destroyed, null],
    'running after a failed restore' => [ThreadSandboxState::Running, ThreadBlockReason::RestoreFailed],
]);

it('names the slot a queued restore waits for', function () {
    terminalEviction(EvictionReason::PersonShare);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now(), 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    $result = terminalOpen($thread);

    expect($result->limit)->toBe('person_share')->and($result->restoring)->toBeTrue();
});

it('reports a failed restore to the app without rebuilding', function (ThreadSandboxState $state) {
    $thread = Thread::factory()->create(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    expect(terminalOpen($thread, restoresInline: false)->outcome)->toBe(TerminalSessionResult::RESTORE_FAILED);
})->with([ThreadSandboxState::Destroyed, ThreadSandboxState::None, ThreadSandboxState::Running]);

it('keeps the denial for the web when a restore failed on a destroyed sandbox', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    expect(terminalOpen($thread)->refusal)->toBe('sandbox_destroyed');
});

it('answers waiting at once and queues the wake for a sleeping or broken sandbox', function (ThreadSandboxState $state, ?ThreadBlockReason $reason, bool $restoring) {
    Queue::fake();
    $thread = Thread::factory()->create(['sandbox_state' => $state, 'blocked_reason' => $reason]);

    $result = terminalOpen($thread);

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->restoring)->toBe($restoring)->and($result->limit)->toBeNull()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $thread->id);
})->with([
    'paused' => [ThreadSandboxState::Paused, null, false],
    'stopped' => [ThreadSandboxState::Stopped, null, false],
    'failed restore' => [ThreadSandboxState::Running, ThreadBlockReason::RestoreFailed, true],
]);

it('names the full cap while waiting for a slot', function (?EvictionReason $reason) {
    Queue::fake();
    terminalEviction($reason);

    $result = terminalOpen(Thread::factory()->paused()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]));

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->limit)->toBe($reason?->value);
})->with([...EvictionReason::cases(), null]);

it('hands a push right refusal from the wake job to the next request, once', function () {
    $thread = Thread::factory()->paused()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('markSessionOpen');
    $sandbox->shouldReceive('ensureAwake')->once()->andThrow(new PushRightNotTaken);
    app()->instance(ThreadSandbox::class, $sandbox);

    $result = terminalOpen($thread);

    expect($result->refusal)->toBe(PushRightNotTaken::CODE)
        ->and(WakeThreadSandboxJob::takeRefusal($thread))->toBeNull();
});

it('builds the socket URL from config or the app URL', function () {
    config()->set('yak.ssh.terminal_ws_url', 'wss://terminal.example.test/ws');
    expect(TerminalSessions::socketUrl())->toBe('wss://terminal.example.test/ws');

    config()->set('yak.ssh.terminal_ws_url', '');
    expect(TerminalSessions::socketUrl())->toBe('wss://yak.example.test/terminal/ws');
});

it('keeps the sandbox awake when a cold start settles before the terminal connects', function () {
    $thread = previewSandboxThread();
    Cache::put("thread-preview:starting:{$thread->id}", true, 300);

    terminalOpen($thread);

    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxResults(3);
    (new StartThreadPreviewJob($thread))->handle(app(ThreadPreviewDevServer::class), app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('redeems a token once, installs the key for the person\'s own shell user and queues their GitHub token', function () {
    Queue::fake([PlaceShellGitHubTokenJob::class]);
    $thread = Thread::factory()->paused()->create();
    $other = Thread::factory()->paused()->create();
    $driver = User::factory()->create();
    $token = terminalToken($thread, $driver);
    $line = sshAreaKeyLine();

    terminalRedeem($token, $line)->assertOk()->assertExactJson([
        'thread_id' => $thread->id,
        'user_id' => $driver->id,
        'address' => SandboxSshAddress::for($thread),
        'container' => $thread->sandbox_container,
        'ttl' => 900,
        'user' => SandboxShellUser::nameFor($driver),
    ]);

    expect(sshAreaLastStdin())->toContain(SandboxShellUser::nameFor($driver) . " restrict,pty {$line}")
        ->and(array_column(sshAreaExecs(), 'threadId'))->not->toContain($other->id);
    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $thread->id && $job->userId === $driver->id);
    terminalRedeem($token)->assertForbidden();

    $this->travel(901)->seconds();
    app(SandboxAuthorizedKeys::class)->sweep();
    expect(sshAreaLastStdin())->not->toContain($line);
});

it('refuses an expired token', function () {
    $token = terminalToken();

    $this->travel(61)->seconds();

    terminalRedeem($token)->assertForbidden()->assertContent('');
});

it('refuses a token redeemed from another origin and burns it', function () {
    $token = terminalToken();

    terminalRedeem($token, origin: 'https://evil.example.test')->assertForbidden();
    terminalRedeem($token)->assertForbidden();
});

it('refuses a redeem with a bad public key', function () {
    terminalRedeem(terminalToken(), 'not a key')->assertForbidden()->assertContent('');
});

it('refuses a redeem after the thread turned private', function () {
    $thread = Thread::factory()->paused()->create();
    $token = terminalToken($thread);

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    terminalRedeem($token)->assertForbidden()->assertContent('');
    expect(sshAreaExecs())->toBe([]);
});

it('lets a terminal stay open only while its person may drive the thread', function () {
    $thread = Thread::factory()->paused()->create();
    $user = User::factory()->create();

    terminalCheck($thread->id, $user->id)->assertOk()->assertExactJson([]);
    terminalCheck(Thread::factory()->paused()->closed()->create()->id, $user->id)->assertForbidden();
    terminalCheck($thread->id, 999_999)->assertForbidden();
    terminalCheck(999_999, $user->id)->assertForbidden();

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    terminalCheck($thread->id, $user->id)->assertForbidden();
});

it('opens shells for everyone who can drive the thread while a person\'s turn runs', function () {
    Http::fake(['api.github.com/user/*' => Http::response([], 404)]);
    $person = User::factory()->withGitHub(1234)->create(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token']);
    $thread = Thread::factory()->paused()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => $person->id, 'author_name' => $person->name]);
    $other = User::factory()->create();

    terminalPost($other, $thread->public_id)->assertOk();
    terminalPost($person, $thread->public_id)->assertOk();
    terminalCheck($thread->id, $other->id)->assertOk();
    terminalRedeem(terminalToken($thread, $other))->assertOk();
    expect(app(SshAccess::class)->denial($other, $thread))->toBeNull();
});

it('answers the app like a missing thread when the policy hides it', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->paused()->create();
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);

    $this->postJson(appThreadPath($thread, '/terminal-sessions'), [], [...phoneHeadersFor($user), 'Origin' => SSH_TERMINAL_ORIGIN])
        ->assertNotFound();
});

it('records only the person of the terminal as a shell user of the thread', function () {
    SshKey::factory()->create();
    $thread = Thread::factory()->paused()->create();
    $driver = User::factory()->create();

    terminalRedeem(terminalToken($thread, $driver))->assertOk();

    expect(DB::table('thread_shell_users')->where('thread_id', $thread->id)->pluck('user_id')->all())->toBe([$driver->id]);
});

it('installs no terminal key when it cannot record the person', function () {
    $thread = Thread::factory()->paused()->create();
    $token = terminalToken($thread);
    $line = sshAreaKeyLine();
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'thread_shell_users')) {
            throw new RuntimeException('The database is gone.');
        }
    });

    terminalRedeem($token, $line)->assertServerError();

    expect(implode('', array_column(sshAreaExecs(), 'stdin')))->not->toContain($line);
});
