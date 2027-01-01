<?php

use App\Models\Thread;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;

it('encodes a thread id as a loopback address', function (int $id, string $address) {
    $thread = new Thread;
    $thread->id = $id;

    expect(SandboxSshAddress::for($thread))->toBe($address);
})->with([
    'documented' => [0x04_12_34, '127.20.18.52'],
    'highest' => [4_194_303, '127.79.255.255'],
]);

it('refuses an id it cannot encode', function () {
    $thread = new Thread;
    $thread->id = 4_194_304;

    SandboxSshAddress::for($thread);
})->throws(OutOfRangeException::class);

it('reads no thread from an address outside its range', function (string $address) {
    expect(SandboxSshAddress::threadFor($address))->toBeNull();
})->with(['127.0.0.1', '10.1.2.3', 'nonsense']);

it('writes each person\'s keys into a root-owned file of their own and never inside a folder a user owns', function () {
    expect(SandboxShellUser::keysScript())
        ->toContain('staging=$(mktemp -d /etc/yak/ssh/.keys.XXXXXX)')
        ->toContain('mv -f "$file" "/etc/yak/ssh/keys.d/$name"')
        ->toContain('[ -e /etc/yak/shell-users-ready ] || exit 40')
        ->toContain('useradd -m -s /bin/bash -G yakshell "$name"')
        ->toContain('chmod 700 "/home/$name"')
        ->toContain('setpriv --reuid="$name" --regid="$name" --init-groups env HOME="/home/$name" sh -c')
        ->not->toContain('sudo')
        ->not->toContain('usermod');
});

it('skips the keys of a name the sandbox has for something else, or one that is not a person\'s', function () {
    expect(SandboxShellUser::keysScript())
        ->toContain('case "$name" in *[!a-z0-9_-]* | root | yak | dev) continue ;; esac')
        ->toContain('id -nG "$name" | tr \' \' \'\n\' | grep -qx yakshell || { echo "taken $name"; continue; }')
        ->toContain('useradd -m -s /bin/bash -G yakshell "$name" || { echo "taken $name"; continue; }');
});

it('points sshd at each person\'s root-owned key file and refuses every login as yak or the old dev', function () {
    $config = SandboxShellUser::sshdConfig();
    $refused = "\n    AuthorizedKeysFile none\n    PermitTTY no\n    DisableForwarding yes\n    ForceCommand echo " . SandboxShellUser::OLD_USER_MESSAGE . ' >&2; exit 1';

    expect($config)->toContain("Match Group yakshell\n    AuthorizedKeysFile /etc/yak/ssh/keys.d/%u\n")
        ->toContain('Match User yak' . $refused)
        ->toContain('Match User dev' . $refused)
        ->and(strpos($config, 'Match User dev'))->toBeLessThan(strpos($config, 'Match Group yakshell'));
});
