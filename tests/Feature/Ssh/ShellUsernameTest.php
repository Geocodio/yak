<?php

use App\Models\User;
use App\Services\Ssh\SandboxShellUser;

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
        ->toContain('id -nG "$name" | tr \' \' \'\n\' | grep -qx yakshell || continue')
        ->toContain('useradd -m -s /bin/bash -G yakshell "$name" || continue');
});
