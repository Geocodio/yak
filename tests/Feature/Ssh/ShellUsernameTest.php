<?php

use App\Enums\ThreadSandboxState;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

function shellUserNamed(string $email, array $state = []): User
{
    return User::factory()->create(['github_id' => null, 'github_login' => null, 'email' => $email, ...$state]);
}

it('names a person\'s sandbox user after their email before the @, even when GitHub is linked', function () {
    $user = User::factory()->withGitHub(10)->create(['github_login' => 'Mathias-Hansen-Long-Login', 'email' => 'mathias@acme.test']);

    expect(SandboxShellUser::nameFor($user))->toBe('mathias')
        ->and($user->fresh()->shell_username)->toBe('mathias');
});

it('falls back to the GitHub login when the email gives nothing usable', function () {
    $user = User::factory()->withGitHub(12)->create(['github_login' => 'Jane-Cooper', 'email' => '123@acme.test']);

    expect(SandboxShellUser::nameFor($user))->toBe('jane-cooper');
});

it('makes the email before the @ safe for useradd and keeps off names the sandbox uses', function (string $email, string $expected) {
    expect(SandboxShellUser::nameFor(shellUserNamed($email)))->toBe($expected)
        ->toMatch(SandboxShellUser::NAME_PATTERN);
})->with([
    'plain' => ['mathias@acme.test', 'mathias'],
    'dots and plus' => ['Jane.Cooper+yak@acme.test', 'jane-cooper-yak'],
    'accents' => ['josé@acme.test', 'jose'],
    'leading digits' => ['42jane@acme.test', 'jane'],
    'nothing usable' => ['123@acme.test', 'person'],
    'too long' => [str_repeat('a', 40) . '@acme.test', str_repeat('a', 28)],
    'root' => ['root@acme.test', 'root-2'],
    'the agent' => ['yak@acme.test', 'yak-2'],
    'the old shared user' => ['dev@acme.test', 'dev-2'],
    'a group' => ['docker@acme.test', 'docker-2'],
]);

it('keeps the name it chose when the person\'s email changes', function () {
    $user = shellUserNamed('jane@acme.test');
    SandboxShellUser::nameFor($user);

    $user->update(['email' => 'jane.renamed@acme.test']);

    expect(SandboxShellUser::nameFor($user->fresh()))->toBe('jane')
        ->and(SandboxShellUser::nameFor($user->id))->toBe('jane');
});

it('numbers a name another person already has', function () {
    $names = array_map(
        fn (string $domain): string => SandboxShellUser::nameFor(shellUserNamed("sam@{$domain}.test")),
        ['acme', 'other', 'third'],
    );

    expect($names)->toBe(['sam', 'sam-2', 'sam-3']);
});

it('moves a person off a name a sandbox already has for a user of its own, counting on from it', function () {
    $user = shellUserNamed('a@acme.test', ['shell_username' => 'app']);
    shellUserNamed('b@acme.test', ['shell_username' => 'app-2']);

    expect(SandboxShellUser::moveOffTakenName('app')?->id)->toBe($user->id)
        ->and($user->fresh()->shell_username)->toBe('app-3');

    SandboxShellUser::moveOffTakenName('app-3');

    expect($user->fresh()->shell_username)->toBe('app-4')
        ->and(SandboxShellUser::moveOffTakenName('nobody-has-this'))->toBeNull();
});

it('writes the keys again under the new name when the sandbox reports a name it already has', function () {
    $user = shellUserNamed('deploy@acme.test');
    $key = SshKey::factory()->forUser($user)->create();
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    app(SandboxManager::class)->queueExecResult(Process::result("taken deploy\n"));

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(sshAreaExecs())->toHaveCount(2)
        ->and(sshAreaExecs()[0]['stdin'])->toContain("deploy restrict,pty,agent-forwarding {$key->public_key}")
        ->and(sshAreaLastStdin())->toContain("deploy-2 restrict,pty,agent-forwarding {$key->public_key}")
        ->and($user->fresh()->shell_username)->toBe('deploy-2');
});

it('gives up renaming after a few rounds and tries again at the next sync', function () {
    $user = shellUserNamed('deploy@acme.test');
    SshKey::factory()->forUser($user)->create();
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    foreach (['deploy', 'deploy-2', 'deploy-3', 'deploy-4'] as $name) {
        app(SandboxManager::class)->queueExecResult(Process::result("taken {$name}\n"));
    }

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(sshAreaExecs())->toHaveCount(4)
        ->and($user->fresh()->shell_username)->toBe('deploy-4');
});

it('prepares the sandbox in order: lock out yak, end its logins, then mark it ready as the last line', function () {
    $script = SandboxShellUser::prepareScript();
    $lines = array_values(array_filter(explode("\n", trim($script))));
    $pattern = '/^sshd(-session)?: yak(@| \[)/';

    expect(strpos($script, 'systemctl try-reload-or-restart ssh'))->toBeLessThan(strpos($script, "pkill -HUP -f '^sshd(-session)?: (yak|dev)(@| \\[)'"))
        ->and(strpos($script, 'pkill'))->toBeLessThan(strpos($script, 'stamp=/run/yak-acl-heal-stamp'))
        ->and(end($lines))->toBe('touch /etc/yak/shell-users-ready')
        ->and($script)->toContain('flock 9')
        ->toContain('setpriv --reuid=yak --regid=yak --init-groups rm -f /home/yak/.ssh/authorized_keys /home/yak/.ssh/authorized_keys2')
        ->toContain('setpriv --reuid=dev --regid=dev --init-groups rm -f /home/dev/.ssh/authorized_keys /home/dev/.ssh/authorized_keys2')
        ->toContain("pkill -HUP -f '^sshd(-session)?: (yak|dev)(@| \\[)'")
        ->toContain('systemctl try-reload-or-restart ssh || systemctl try-reload-or-restart sshd')
        ->not->toContain("sshd -t || { rm -f \"\$conf\"; exit 1; }\n    systemctl")
        ->toContain('apt-get update -qq </dev/null')
        ->toContain('apt-get install -y -qq acl </dev/null')
        ->toMatch('~install -d -m 755 /run/sshd\n\s+sshd -t ~')
        ->and(preg_match($pattern, 'sshd-session: yak@pts/0'))->toBe(1)
        ->and(preg_match($pattern, 'sshd: yak [priv]'))->toBe(1)
        ->and(preg_match($pattern, 'incus exec box -- sudo -u yak sh'))->toBe(0)
        ->and(preg_match($pattern, 'sshd: dev@pts/0'))->toBe(0);
});

it('stops before the ready marker when the agent sign-ins are not owner-only, and the owner-only steps stop on the first error', function () {
    $script = SandboxShellUser::prepareScript();
    $loop = 'for entry in /home/yak/.config /home/yak/.config/yak /home/yak/.ssh; do';

    expect($script)->toContain("sh -c 'set -e\nchmod o-w /home/yak\nsetfacl -m g:yakshell:--x /home/yak")
        ->toContain($loop)
        ->toContain('"$(stat -c %a "$entry")" != 700')
        ->toContain('/home/yak/.gitconfig is not owner-only')
        ->and(strpos($script, $loop))->toBeGreaterThan(strpos($script, 'setpriv --reuid=yak --regid=yak --init-groups sh -c'))
        ->and(strpos($script, '/home/yak/.gitconfig is not owner-only'))->toBeLessThan(strpos($script, 'touch /etc/yak/shell-users-ready'));
});

it('makes the sandbox ready for people\'s users: no sudo or docker, sign-ins closed, group ACLs that keep 0600 files owner-only', function () {
    config()->set('yak.sandbox.workspace_path', '/srv/code');

    expect(SandboxShellUser::prepareScript())->toContain('getent group yakshell >/dev/null || groupadd yakshell')
        ->toContain('passwd -l dev')
        ->toContain('/home/yak/.claude-*')
        ->toContain('chmod 700 "$entry"')
        ->toContain('chmod 600 /home/yak/.gitconfig')
        ->toContain("'/srv/code' '/home/yak/extras'")
        ->toContain('d:g:yakshell:rwX,d:u:yak:rwX')
        ->toContain("previous=\nowners=")
        ->toContain('GlobalKnownHostsFile /etc/yak/ssh/github_known_hosts')
        ->toContain('github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl')
        ->toContain('/etc/profile.d/yak-github-ssh.sh')
        ->toContain('-perm -g+r ! -perm -g+w')
        ->toContain('chmod g+rwX {} +')
        ->toContain('PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright')
        ->not->toContain('usermod -aG')
        ->not->toContain('NOPASSWD')
        ->not->toContain('/workspace')
        ->not->toContain('yak-shell-cg');
});

it('heals only what changed since the last pass, and never as root over folders a user owns', function () {
    $script = SandboxShellUser::healScript();

    expect($script)->toContain('-cnewer "$stamp"')
        ->toContain('/run/yak-acl-heal-stamp')
        ->toContain('mv -f "$fresh" "$stamp"')
        ->toContain('owners="yak $(getent group yakshell | cut -d: -f4 | tr , \' \')"')
        ->toContain('for owner in $owners; do')
        ->toContain('setpriv --reuid="$owner" --regid="$owner" --init-groups sh -c')
        ->toContain('-user "$owner"')
        ->not->toContain('setfacl -R')
        ->and(preg_match('/^find /m', SandboxShellUser::prepareScript() . $script))->toBe(0);
});

it('prepares a sandbox without the marker and leaves a prepared one alone', function () {
    $thread = Thread::factory()->paused()->create();
    $sandboxes = app(SandboxManager::class);

    SandboxShellUser::ensureReady($sandboxes, $thread);
    expect($sandboxes->calls)->toHaveCount(1);

    $sandboxes->calls = [];
    $sandboxes->queueExecResult(Process::result('', '', 1));
    SandboxShellUser::ensureReady($sandboxes, $thread);
    expect($sandboxes->calls)->toHaveCount(2)
        ->and(sshAreaExecs()[1]['command'][2])->toContain(base64_encode(SandboxShellUser::prepareScript()));
});

it('refuses a sandbox that could not be prepared', function () {
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result('', '', 1));
    $sandboxes->queueExecResult(Process::result('', 'E: no network', 100));

    expect(fn () => SandboxShellUser::ensureReady($sandboxes, Thread::factory()->paused()->create()))->toThrow(RuntimeException::class, 'E: no network');
});
