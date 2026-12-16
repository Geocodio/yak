<?php

use App\Enums\ThreadSandboxState;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshPublicKey;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Process;

function sshKeysRunningThread(array $state = []): Thread
{
    return Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, ...$state]);
}

function ephemeralKey(): SshPublicKey
{
    return SshPublicKey::parse('ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32)));
}

function writtenContent(Thread $thread): string
{
    $calls = array_values(array_filter(
        app(SandboxManager::class)->calls,
        fn (array $call): bool => $call['operation'] === 'exec' && $call['threadId'] === $thread->id,
    ));

    return (string) end($calls)['arguments']['stdin'];
}

it('writes only the keys of people who may drive the thread', function () {
    $owner = User::factory()->create();
    $ownerKey = SshKey::factory()->forUser($owner)->create();
    $strangerKey = SshKey::factory()->create();
    $thread = sshKeysRunningThread(['visibility' => 'private', 'owner_user_id' => $owner->id]);

    app(SandboxAuthorizedKeys::class)->sync($thread);

    $content = writtenContent($thread);
    expect($content)->toContain("restrict,pty {$ownerKey->public_key}\n")
        ->and($content)->not->toContain($strangerKey->public_key);
});

it('writes every keyed user for a team thread', function () {
    $first = SshKey::factory()->create();
    $second = SshKey::factory()->create();
    $thread = sshKeysRunningThread();

    app(SandboxAuthorizedKeys::class)->sync($thread);

    expect(writtenContent($thread))->toContain($first->public_key)->toContain($second->public_key);
});

it('writes the keys for the dev user and a refusing copy for the old yak user', function () {
    $thread = sshKeysRunningThread();

    app(SandboxAuthorizedKeys::class)->sync($thread);

    $call = app(SandboxManager::class)->calls[0];
    $script = SandboxShellUser::syncScript('Yak', 'yak@noreply.github.com');
    expect($call['arguments']['command'])->toBe(SandboxShellUser::syncCommand('Yak', 'yak@noreply.github.com'))
        ->and($call['arguments']['command'][2])->toContain(base64_encode($script))
        ->and($script)->toContain('install -d -o dev -g dev -m 700 /home/dev/.ssh')
        ->toContain('cat > /home/dev/.ssh/authorized_keys.new')
        ->toContain('mv -f /home/dev/.ssh/authorized_keys.new /home/dev/.ssh/authorized_keys')
        ->toContain('restrict,command="echo ' . SandboxShellUser::OLD_USER_MESSAGE . ' >\\&2; exit 1" ')
        ->toContain('/home/yak/.ssh/authorized_keys');
});

it('ends the shells people opened as yak once, behind a marker, and only sshd sessions', function () {
    $script = SandboxShellUser::syncScript('Yak', 'yak@noreply.github.com');

    expect($script)->toContain("if [ ! -e /etc/yak/dev-user-ready ]; then\n    pkill -HUP -f '^sshd(-session)?: yak(@| \\[)' || true")
        ->toContain('touch /etc/yak/dev-user-ready')
        ->and(strpos($script, 'pkill'))->toBeLessThan(strpos($script, 'touch /etc/yak/dev-user-ready'))
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd-session: yak@pts/0'))->toBe(1)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd: yak [priv]'))->toBe(1)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'incus exec box -- sudo -u yak sh'))->toBe(0)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd: dev@pts/0'))->toBe(0);
});

it('makes the sandbox ready for dev: no sudo or docker, sign-ins closed, ACLs both ways, old locks gone', function () {
    $script = SandboxShellUser::syncScript('Yak', 'yak@noreply.github.com');

    expect($script)->toContain('useradd -m -u 1002 -s /bin/bash "$user"')
        ->toContain('gpasswd -d "$user" "$group"')
        ->toContain('chmod 700 /home/yak/.config/yak')
        ->toContain('chmod 600 /home/yak/.gitconfig')
        ->toContain('setfacl -m u:dev:--x /home/yak')
        ->toContain('setfacl -R -d -m u:dev:rwX,u:yak:rwX "$folder"')
        ->toContain('for entry in /home/yak/.config /home/yak/.ssh /home/yak/.claude')
        ->toContain('chmod 700 "$entry"')
        ->toContain('PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright')
        ->toContain('/etc/profile.d/yak-tools.sh')
        ->not->toContain('yak-shell')
        ->not->toContain('cgroup')
        ->not->toContain('docker "')
        ->toContain("git config --global --add safe.directory '*'")
        ->not->toContain('NOPASSWD')
        ->and(SandboxShellUser::WORKSPACE_FOLDERS)->toContain('/workspace');
});

it('adds an ephemeral key until its ttl passes', function () {
    $thread = sshKeysRunningThread();
    $key = ephemeralKey();

    app(SandboxAuthorizedKeys::class)->addEphemeral($thread, $key, 900);
    expect(writtenContent($thread))->toContain("restrict,pty {$key->line()}");

    $this->travel(901)->seconds();
    app(SandboxAuthorizedKeys::class)->sync($thread);
    expect(writtenContent($thread))->not->toContain($key->line());
});

it('removes an ephemeral key', function () {
    $thread = sshKeysRunningThread();
    $key = ephemeralKey();
    $keys = app(SandboxAuthorizedKeys::class);

    $keys->addEphemeral($thread, $key, 900);
    $keys->removeEphemeral($thread, $key->fingerprint);

    expect(writtenContent($thread))->not->toContain($key->line());
});

it('sweeps expired ephemeral keys and re-syncs only running sandboxes', function () {
    $running = sshKeysRunningThread();
    $paused = Thread::factory()->paused()->create();
    $keys = app(SandboxAuthorizedKeys::class);
    $keys->addEphemeral($running, ephemeralKey(), 60);
    $keys->addEphemeral($paused, ephemeralKey(), 60);
    app(SandboxManager::class)->calls = [];

    $this->travel(120)->seconds();
    $keys->sweep();

    $execs = array_column(app(SandboxManager::class)->calls, 'threadId');
    expect($execs)->toBe([$running->id]);

    app(SandboxManager::class)->calls = [];
    $keys->sweep();
    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('does not swallow a failed write', function () {
    $thread = sshKeysRunningThread();
    app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: 'disk full', exitCode: 1));

    app(SandboxAuthorizedKeys::class)->sync($thread);
})->throws(RuntimeException::class, 'disk full');
