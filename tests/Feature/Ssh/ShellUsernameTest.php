<?php

use App\Models\User;
use App\Services\Ssh\SandboxShellUser;

it('names a person\'s sandbox user after their GitHub login', function () {
    $user = User::factory()->withGitHub(10)->create(['github_login' => 'Jane-Cooper']);

    expect(SandboxShellUser::nameFor($user))->toBe('jane-cooper')
        ->and($user->fresh()->shell_username)->toBe('jane-cooper');
});

it('uses the email before the @ for a person without GitHub, made safe for useradd', function (string $email, string $expected) {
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

it('keeps the name it chose when the person renames their GitHub account', function () {
    $user = User::factory()->withGitHub(11)->create(['github_login' => 'jane']);
    SandboxShellUser::nameFor($user);

    $user->update(['github_login' => 'jane-renamed']);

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
