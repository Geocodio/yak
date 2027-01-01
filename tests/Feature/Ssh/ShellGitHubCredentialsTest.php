<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellUserMissing;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

beforeEach(function () {
    $this->person = User::factory()->withGitHub(4242)->create([
        'name' => 'Dana Whitfield',
        'github_login' => 'dana-whitfield-long-login',
        'email' => 'dana@acme.test',
        'github_access_token' => 'ghu_dana',
        'github_refresh_token' => 'ghr_dana',
        'github_access_token_expires_at' => now()->addHours(8),
        'github_refresh_token_expires_at' => now()->addMonths(5),
    ]);
    $this->thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->shells = app(ShellGitHubCredentials::class);
});

function shellTokenHolders(): array
{
    return app(ShellGitHubCredentials::class)->threadsHoldingTokenOf(test()->person->id);
}

/** Places the token, then lets the sweep find no shell open. */
function sweepClosedShell(): void
{
    test()->shells->place(test()->person, test()->thread);
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_SHELL));
    test()->travel(5)->minutes();
    test()->shells->sweep();
}

function fakeShellTokenRotation(int $status = 200): void
{
    Http::fake(['github.com/login/oauth/access_token' => Http::response([
        'access_token' => 'ghu_next',
        'refresh_token' => 'ghr_next',
        'expires_in' => 28800,
        'refresh_token_expires_in' => 15897600,
    ], $status)]);
}

it('writes the person\'s token on stdin as their own shell user, with their GitHub noreply identity', function () {
    $this->shells->place($this->person, $this->thread);

    [$write] = sshAreaExecs();
    $script = ShellGitHubCredentials::writeScript($this->person);
    expect($write['stdin'])->toBe('ghu_dana')
        ->and($write['command'][2])->toContain(base64_encode($script))
        ->and(implode(' ', $write['command']))->not->toContain('ghu_dana')
        ->and($script)->toContain('exec setpriv --reuid=dana --regid=dana --init-groups env HOME=/home/dana')
        ->toContain("'Dana Whitfield' '4242+dana-whitfield-long-login@users.noreply.github.com'")
        ->toContain('umask 077')
        ->toContain('chmod 700 "$HOME/.config" "$HOME/.config/yak"')
        ->not->toContain('ghu_dana')
        ->and(shellTokenHolders())->toBe([$this->thread->id]);
});

it('gives no token to a person without a linked GitHub account, only their identity', function () {
    $person = User::factory()->create(['github_id' => null, 'github_login' => null, 'email' => 'sam@example.com']);

    $this->shells->place($person, $this->thread);

    expect(sshAreaLastStdin())->toBe('')
        ->and(ShellGitHubCredentials::gitIdentity($person))->toBe([$person->name, 'sam@example.com'])
        ->and($this->shells->threadsHoldingTokenOf($person->id))->toBe([]);
});

it('gives no token in a thread under public repo limits, where outside text drives the agent', function () {
    Thread::query()->withoutGlobalScopes()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);

    $this->shells->place($this->person, $this->thread->fresh());

    expect(sshAreaLastStdin())->toBe('');
});

it('gives no token that cannot be rotated', function () {
    $this->person->forceFill(['github_refresh_token' => null])->save();

    $this->shells->place($this->person, $this->thread);

    expect(sshAreaLastStdin())->toBe('');
});

it('says when the person\'s shell user is not in the sandbox yet', function () {
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_USER));

    expect(fn () => $this->shells->place($this->person, $this->thread))->toThrow(ShellUserMissing::class)
        ->and(shellTokenHolders())->toBe([]);
});

it('leaves a shell that is still connecting alone', function () {
    $this->shells->place($this->person, $this->thread);
    app(SandboxManager::class)->calls = [];

    $this->travel(60)->seconds();
    $this->shells->sweep();

    expect(sshAreaExecs())->toBe([]);
});

it('keeps the token of an open shell and renews it only before it ends', function () {
    Queue::fake();
    $this->shells->place($this->person, $this->thread);
    app(SandboxManager::class)->calls = [];

    $this->travel(5)->minutes();
    $this->shells->sweep();

    expect(sshAreaExecs()[0]['command'][2])->toContain(base64_encode(ShellGitHubCredentials::checkScript($this->person)))
        ->and(ShellGitHubCredentials::checkScript($this->person))->toContain("pgrep -u dana -f '^sshd(-session)?: dana@'")
        ->and(shellTokenHolders())->toBe([$this->thread->id]);
    Queue::assertNotPushed(PlaceShellGitHubTokenJob::class);

    $this->travel(8)->hours();
    $this->shells->sweep();

    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $this->thread->id && $job->userId === $this->person->id);
});

it('removes the token and ends it at GitHub once the person\'s last shell has closed', function () {
    Queue::fake();
    fakeShellTokenRotation();

    sweepClosedShell();

    expect(ShellGitHubCredentials::checkScript($this->person))->toContain('setpriv --reuid=dana --regid=dana --init-groups rm -f /home/dana/.config/yak/gh-token')
        ->and($this->person->fresh()->github_access_token)->toBe('ghu_next')
        ->and(shellTokenHolders())->toBe([]);
});

it('keeps the entry for the next sweep when GitHub does not confirm the token ended', function () {
    fakeShellTokenRotation(500);

    sweepClosedShell();

    expect(shellTokenHolders())->toBe([$this->thread->id]);
});

it('ends the token of a sandbox that stopped running without asking it', function () {
    Queue::fake();
    fakeShellTokenRotation();
    $this->shells->place($this->person, $this->thread);
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    app(SandboxManager::class)->calls = [];

    $this->travel(5)->minutes();
    $this->shells->sweep();

    expect(sshAreaExecs())->toBe([])
        ->and($this->person->fresh()->github_access_token)->toBe('ghu_next')
        ->and(shellTokenHolders())->toBe([]);
});

it('leaves the token alive while another shell of the person still holds it', function () {
    $other = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->shells->place($this->person, $this->thread);
    $this->travel(5)->minutes();
    $this->shells->place($this->person, $other);
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_SHELL));

    $this->shells->sweep();

    expect($this->person->fresh()->github_access_token)->toBe('ghu_dana')
        ->and(shellTokenHolders())->toBe([$other->id]);
});

it('spreads a refreshed token to the shells that hold the old one', function () {
    $this->shells->place($this->person, $this->thread);
    Queue::fake();

    app()->call([new SpreadPersonGhTokenJob($this->person->id), 'handle']);

    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $this->thread->id && $job->userId === $this->person->id);
});

it('makes the person\'s shell user with a key sync and places the token when it was missing', function () {
    SshKey::factory()->forUser($this->person)->create();
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_USER));

    app()->call([new PlaceShellGitHubTokenJob($this->thread->id, $this->person->id), 'handle']);

    $execs = sshAreaExecs();
    expect($execs)->toHaveCount(3)
        ->and($execs[1]['command'])->toBe(SandboxShellUser::keysCommand())
        ->and($execs[1]['stdin'])->toContain('dana restrict,pty,agent-forwarding')
        ->and($execs[2]['stdin'])->toBe('ghu_dana');
});

it('places nothing in a thread the person may not open a shell in', function (Closure $make) {
    app()->call([new PlaceShellGitHubTokenJob($make()->id, $this->person->id), 'handle']);

    expect(sshAreaExecs())->toBe([]);
})->with([
    'private thread of another' => fn () => Thread::factory()->paused()->private()->create(['sandbox_state' => ThreadSandboxState::Running]),
    'closed thread' => fn () => Thread::factory()->paused()->closed()->create(['sandbox_state' => ThreadSandboxState::Running]),
]);

it('sweeps every minute', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === 'ssh:sweep-shell-github-tokens');

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});
