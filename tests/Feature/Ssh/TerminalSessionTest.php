<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\PlaceShellGitHubTokenJob;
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
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const TERMINAL_ORIGIN = 'https://yak.example.test';

beforeEach(function () {
    shellsReadyForNewThreads();
    config()->set('app.url', TERMINAL_ORIGIN);
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    config()->set('yak.ssh.internal_token', 'secret-token');
    config()->set('yak.ssh.terminal_ws_url', 'wss://yak.example.test/terminal/ws');
});

function openTerminal(User $user, int|string $threadId, string $origin = TERMINAL_ORIGIN)
{
    return test()->actingAs($user)->withHeader('Origin', $origin)->postJson("/threads/{$threadId}/terminal-sessions");
}

function terminalKeyLine(): string
{
    return 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32));
}

function redeemTerminal(string $token, ?string $publicKey = null, string $origin = TERMINAL_ORIGIN)
{
    return test()->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => $publicKey ?? terminalKeyLine(),
        'origin' => $origin,
    ]);
}

function liveTeamThread(): Thread
{
    return Thread::factory()->paused()->create();
}

it('issues a token and wakes the sandbox', function () {
    $thread = liveTeamThread();
    $user = User::factory()->create();

    $response = openTerminal($user, $thread->public_id)->assertOk();

    expect($response->json('token'))->toBeString()->not->toBeEmpty()
        ->and($response->json('url'))->toBe('wss://yak.example.test/terminal/ws?token=' . $response->json('token'))
        ->and($response->json('expires_at'))->toBeString()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('stores only a hash of the token', function () {
    $token = openTerminal(User::factory()->create(), liveTeamThread()->public_id)->json('token');

    expect(Cache::get('ssh:terminal-token:' . $token))->toBeNull()
        ->and(Cache::get('ssh:terminal-token:' . hash('sha256', $token)))->toBeArray();
});

it('answers 202 waiting when no sandbox slot is free', function () {
    config(['yak.threads.awake_cap' => 1]);
    Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create();

    openTerminal(User::factory()->create(), $thread->public_id)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'global_cap', 'restoring' => false]);
});

it('names the per person share as the limit when the owner is at their share', function () {
    config(['yak.threads.person_awake_cap' => 1]);
    $user = User::factory()->create();
    Thread::factory()->paused()->create(['owner_user_id' => $user->id, 'sandbox_state' => ThreadSandboxState::Running]);
    $thread = Thread::factory()->stopped()->create(['owner_user_id' => $user->id]);
    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    openTerminal($user, $thread->public_id)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => 'person_share', 'restoring' => false]);
});

it('lets a person a private thread is shared with open a terminal, like a driver', function () {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->paused()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);

    openTerminal($viewer, $thread->public_id)->assertOk();
});

it('answers a hidden private thread exactly like a missing one', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $admin = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);
    $thread = Thread::factory()->paused()->private($owner)->create();

    $missing = openTerminal($other, 'zzzzzzzz');

    foreach ([$other, $admin] as $person) {
        $hidden = openTerminal($person, $thread->public_id);
        expect($hidden->getStatusCode())->toBe(404)->and($hidden->json('message'))->toBe($missing->json('message'));
    }

    openTerminal($owner, $thread->public_id)->assertOk();
});

it('maps unavailable threads to 409 codes', function (Closure $make, string $error) {
    openTerminal(User::factory()->create(), $make()->public_id)->assertStatus(409)->assertJson(['error' => $error]);
})->with([
    'closed' => [fn () => Thread::factory()->paused()->closed()->create(), 'thread_closed'],
    'device' => [fn () => Thread::factory()->paused()->ownedByDevice()->create(), 'thread_owned_by_device'],
    'destroyed' => [fn () => Thread::factory()->destroyed()->create(), 'sandbox_destroyed'],
]);

it('refuses an origin that is not allowed', function () {
    $thread = liveTeamThread();
    $user = User::factory()->create();

    openTerminal($user, $thread->public_id, 'https://evil.example.test')->assertForbidden();
    test()->actingAs($user)->postJson("/threads/{$thread->public_id}/terminal-sessions")->assertForbidden();

    config(['yak.ssh.terminal_allowed_origins' => ['https://alt.example.test']]);
    openTerminal($user, $thread->public_id, 'https://alt.example.test')->assertOk();
});

it('redeems a token once, installs the key for the person\'s own shell user and queues their GitHub token', function () {
    Queue::fake([PlaceShellGitHubTokenJob::class]);
    $thread = liveTeamThread();
    $driver = User::factory()->create();
    $token = openTerminal($driver, $thread->public_id)->json('token');
    $line = terminalKeyLine();

    redeemTerminal($token, $line)->assertOk()->assertExactJson([
        'thread_id' => $thread->id,
        'user_id' => $driver->id,
        'address' => SandboxSshAddress::for($thread),
        'container' => $thread->sandbox_container,
        'ttl' => 900,
        'user' => SandboxShellUser::nameFor($driver),
    ]);

    $installed = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->last()['arguments']['stdin'];
    expect($installed)->toContain(SandboxShellUser::nameFor($driver) . " restrict,pty {$line}");
    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $thread->id && $job->userId === $driver->id);

    redeemTerminal($token)->assertForbidden();
});

it('records only the person of the terminal as a shell user of the thread', function () {
    SshKey::factory()->create();
    $thread = liveTeamThread();
    $driver = User::factory()->create();

    redeemTerminal(openTerminal($driver, $thread->public_id)->json('token'))->assertOk();

    expect(DB::table('thread_shell_users')->where('thread_id', $thread->id)->pluck('user_id')->all())->toBe([$driver->id]);
});

it('installs no terminal key when it cannot record the person', function () {
    $thread = liveTeamThread();
    $token = openTerminal(User::factory()->create(), $thread->public_id)->json('token');
    $line = terminalKeyLine();
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'thread_shell_users')) {
            throw new RuntimeException('The database is gone.');
        }
    });

    redeemTerminal($token, $line)->assertServerError();

    expect(collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->pluck('arguments.stdin')->implode(''))->not->toContain($line);
});

it('refuses an expired token', function () {
    $token = openTerminal(User::factory()->create(), liveTeamThread()->public_id)->json('token');

    $this->travel(61)->seconds();

    redeemTerminal($token)->assertForbidden()->assertContent('');
});

it('refuses a token redeemed from another origin and burns it', function () {
    $token = openTerminal(User::factory()->create(), liveTeamThread()->public_id)->json('token');

    redeemTerminal($token, origin: 'https://evil.example.test')->assertForbidden();
    redeemTerminal($token)->assertForbidden();
});

it('opens only the thread the token was issued for', function () {
    $first = liveTeamThread();
    $second = liveTeamThread();
    $token = openTerminal(User::factory()->create(), $first->public_id)->json('token');

    redeemTerminal($token)->assertJsonPath('thread_id', $first->id);

    $execs = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->pluck('threadId')->unique()->all();
    expect($execs)->not->toContain($second->id);
});

it('refuses a redeem after the thread turned private', function () {
    $thread = liveTeamThread();
    $token = openTerminal(User::factory()->create(), $thread->public_id)->json('token');

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    redeemTerminal($token)->assertForbidden()->assertContent('');
});

it('refuses a bad public key and a missing internal token', function () {
    $token = openTerminal(User::factory()->create(), liveTeamThread()->public_id)->json('token');

    redeemTerminal($token, 'not a key')->assertForbidden();

    $token = openTerminal(User::factory()->create(), liveTeamThread()->public_id)->json('token');
    $this->withToken('wrong')->postJson('/internal/ssh/terminal/redeem', ['token' => $token, 'public_key' => terminalKeyLine(), 'origin' => TERMINAL_ORIGIN])->assertUnauthorized();
});

it('sweeps the short-lived key after its ttl', function () {
    $thread = liveTeamThread();
    $token = openTerminal(User::factory()->create(), $thread->public_id)->json('token');
    $line = terminalKeyLine();
    redeemTerminal($token, $line)->assertOk();
    $thread->update(['sandbox_state' => ThreadSandboxState::Running]);

    $this->travel(901)->seconds();
    app(SandboxAuthorizedKeys::class)->sweep();

    $installed = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->last()['arguments']['stdin'];
    expect($installed)->not->toContain($line);
});

function checkTerminal(int $threadId, int $userId, string $token = 'secret-token')
{
    return test()->withToken($token)->postJson('/internal/ssh/terminal/check', ['thread_id' => $threadId, 'user_id' => $userId]);
}

it('confirms a driver may keep the terminal open', function () {
    checkTerminal(liveTeamThread()->id, User::factory()->create()->id)->assertOk()->assertExactJson([]);
});

it('denies the check once the thread turned private for someone else', function () {
    $thread = liveTeamThread();
    $user = User::factory()->create();
    checkTerminal($thread->id, $user->id)->assertOk();

    $thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    checkTerminal($thread->id, $user->id)->assertForbidden();
});

it('denies the check for a closed thread, a missing user or a missing thread', function () {
    $user = User::factory()->create();

    checkTerminal(Thread::factory()->paused()->closed()->create()->id, $user->id)->assertForbidden();
    checkTerminal(liveTeamThread()->id, 999_999)->assertForbidden();
    checkTerminal(999_999, $user->id)->assertForbidden();
});

it('rejects the check without the internal token', function () {
    $thread = liveTeamThread();

    checkTerminal($thread->id, 1, 'wrong')->assertUnauthorized();
    test()->postJson('/internal/ssh/terminal/check', ['thread_id' => $thread->id, 'user_id' => 1])->assertUnauthorized();
});

it('tells the web a queued restore is running', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now()]);

    openTerminal(User::factory()->create(), $thread->public_id)->assertStatus(202)->assertExactJson(['limit' => null, 'restoring' => true, 'state' => 'waiting']);
});

it('sends no GitHub request when the person cannot see the thread', function () {
    Http::fake();
    $thread = Thread::factory()->paused()->private()->create();
    $viewer = User::factory()->create(['github_id' => 12345]);

    openTerminal($viewer, $thread->public_id)->assertNotFound();

    Http::assertNothingSent();
});

/** A thread whose running turn works for a person with a linked GitHub account. */
function personTurnThread(User $person): Thread
{
    $thread = liveTeamThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => $person->id, 'author_name' => $person->name]);

    return $thread;
}

it('opens shells for everyone who can drive the thread while a person\'s turn runs', function () {
    $person = User::factory()->withGitHub(random_int(1000, 999999))->create(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token']);
    $thread = personTurnThread($person);
    $other = User::factory()->create();

    openTerminal($other, $thread->public_id)->assertOk();
    openTerminal($person, $thread->public_id)->assertOk();
    checkTerminal($thread->id, $other->id)->assertOk();
    redeemTerminal(app(TerminalTokens::class)->issue($other, $thread, TERMINAL_ORIGIN))->assertOk();
    expect(app(SshAccess::class)->denial($other, $thread))->toBeNull();
});
