<?php

use App\Enums\ThreadSandboxState;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Process;

it('names a person\'s sandbox user after their email before the @, even when GitHub is linked', function () {
    $user = User::factory()->withGitHub(10)->create(['github_login' => 'Mathias-Hansen-Long-Login', 'email' => 'mathias@acme.test']);

    expect(SandboxShellUser::nameFor($user))->toBe('mathias')
        ->and($user->fresh()->shell_username)->toBe('mathias');
});

it('falls back to the GitHub login when the email gives nothing usable', function () {
    $user = User::factory()->withGitHub(12)->create(['github_login' => 'Jane-Cooper', 'email' => '123@acme.test']);

    expect(SandboxShellUser::nameFor($user))->toBe('jane-cooper');
});

it('makes the email before the @ safe for useradd', function (string $email, string $expected) {
    $user = User::factory()->create(['github_id' => null, 'github_login' => null, 'email' => $email]);

    expect(SandboxShellUser::nameFor($user))->toBe($expected)
        ->and(preg_match(SandboxShellUser::NAME_PATTERN, $expected))->toBe(1);
})->with([
    'plain' => ['mathias@acme.test', 'mathias'],
    'dots and plus' => ['Jane.Cooper+yak@acme.test', 'jane-cooper-yak'],
    'accents' => ['josé@acme.test', 'jose'],
    'leading digits' => ['42jane@acme.test', 'jane'],
    'nothing usable' => ['123@acme.test', 'person'],
    'too long' => [str_repeat('a', 40) . '@acme.test', str_repeat('a', 28)],
]);

it('keeps the name it chose when the person\'s email changes', function () {
    $user = User::factory()->create(['github_id' => null, 'email' => 'jane@acme.test']);
    SandboxShellUser::nameFor($user);

    $user->update(['email' => 'jane.renamed@acme.test']);

    expect(SandboxShellUser::nameFor($user->fresh()))->toBe('jane')
        ->and(SandboxShellUser::nameFor($user->id))->toBe('jane');
});

it('numbers a name another person already has', function () {
    $first = User::factory()->create(['github_id' => null, 'email' => 'sam@acme.test']);
    $second = User::factory()->create(['github_id' => null, 'email' => 'sam@other.test']);
    $third = User::factory()->create(['github_id' => null, 'email' => 'sam@third.test']);

    expect([SandboxShellUser::nameFor($first), SandboxShellUser::nameFor($second), SandboxShellUser::nameFor($third)])
        ->toBe(['sam', 'sam-2', 'sam-3']);
});

it('never gives a person a name the sandbox already uses', function (string $email, string $expected) {
    $user = User::factory()->create(['github_id' => null, 'email' => $email]);

    expect(SandboxShellUser::nameFor($user))->toBe($expected);
})->with([
    'root' => ['root@acme.test', 'root-2'],
    'the agent' => ['yak@acme.test', 'yak-2'],
    'the old shared user' => ['dev@acme.test', 'dev-2'],
    'a group' => ['docker@acme.test', 'docker-2'],
]);

it('skips the keys of a name the sandbox has for something else, or one that is not a person\'s', function () {
    $script = SandboxShellUser::keysScript();

    expect($script)->toContain('case "$name" in *[!a-z0-9_-]* | root | yak | dev) continue ;; esac')
        ->toContain('id -nG "$name" | tr \' \' \'\n\' | grep -qx yakshell || { echo "taken $name"; continue; }')
        ->toContain('useradd -m -s /bin/bash -G yakshell "$name" || { echo "taken $name"; continue; }');
});

it('moves a person off a name a sandbox already has for a user of its own, counting on from it', function () {
    $user = User::factory()->create(['github_id' => null, 'email' => 'deploy-team@acme.test']);
    $user->forceFill(['shell_username' => 'app'])->save();
    User::factory()->create(['github_id' => null, 'email' => 'x@acme.test'])->forceFill(['shell_username' => 'app-2'])->save();

    expect(SandboxShellUser::moveOffTakenName('app')?->id)->toBe($user->id)
        ->and($user->fresh()->shell_username)->toBe('app-3');

    SandboxShellUser::moveOffTakenName('app-3');
    expect($user->fresh()->shell_username)->toBe('app-4')
        ->and(SandboxShellUser::moveOffTakenName('nobody-has-this'))->toBeNull();
});

it('writes the keys again under the new name when the sandbox reports a name it already has', function () {
    $user = User::factory()->create(['github_id' => null, 'email' => 'deploy@acme.test']);
    $key = SshKey::factory()->forUser($user)->create();
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    app(SandboxManager::class)->queueExecResult(Process::result("taken deploy\n"));

    app(SandboxAuthorizedKeys::class)->sync($thread);

    $writes = array_values(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'));
    expect($writes)->toHaveCount(2)
        ->and($writes[0]['arguments']['stdin'])->toContain("deploy restrict,pty,agent-forwarding {$key->public_key}")
        ->and($writes[1]['arguments']['stdin'])->toContain("deploy-2 restrict,pty,agent-forwarding {$key->public_key}")
        ->and($user->fresh()->shell_username)->toBe('deploy-2')
        ->and(SandboxShellUser::keysScript())->toContain('|| { echo "taken $name"; continue; }');
});

it('gives up renaming after a few rounds and tries again at the next sync', function () {
    $user = User::factory()->create(['github_id' => null, 'email' => 'deploy@acme.test']);
    SshKey::factory()->forUser($user)->create();
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    foreach (['deploy', 'deploy-2', 'deploy-3', 'deploy-4'] as $name) {
        app(SandboxManager::class)->queueExecResult(Process::result("taken {$name}\n"));
    }

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'))->toHaveCount(4)
        ->and($user->fresh()->shell_username)->toBe('deploy-4');
});
