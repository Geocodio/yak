<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellNotReady;
use App\Jobs\PrepareShellUserJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshPublicKey;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalSessions;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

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

it('writes the keys into a root-owned file and never inside a folder a user owns', function () {
    $thread = sshKeysRunningThread();

    app(SandboxAuthorizedKeys::class)->sync($thread);

    $call = app(SandboxManager::class)->calls[0];
    $script = SandboxShellUser::keysScript();
    expect($call['arguments']['command'])->toBe(SandboxShellUser::keysCommand())
        ->and($call['arguments']['command'][2])->toContain(base64_encode($script))
        ->and($script)->toContain('tmp=$(mktemp /etc/yak/ssh/keys.XXXXXX)')
        ->toContain('mv -f "$tmp" /etc/yak/ssh/keys')
        ->toContain('[ -e /etc/yak/shell-user-ready ] || exit 40')
        ->not->toContain('/home/');
});

it('asks for the sandbox to be prepared when the keys cannot be written yet', function () {
    Queue::fake();
    $thread = sshKeysRunningThread();
    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));

    expect(fn () => app(SandboxAuthorizedKeys::class)->sync($thread))->toThrow(ShellNotReady::class, 'being prepared');
    Queue::assertPushed(PrepareShellUserJob::class, fn (PrepareShellUserJob $job): bool => $job->threadId === $thread->id);
});

it('points sshd at the root-owned key file for dev and refuses every login as yak', function () {
    $config = SandboxShellUser::sshdConfig();

    expect($config)->toContain("Match User dev\n    AuthorizedKeysFile /etc/yak/ssh/keys\n")
        ->toContain("Match User yak\n    AuthorizedKeysFile none\n    PermitTTY no\n    DisableForwarding yes\n    ForceCommand echo " . SandboxShellUser::OLD_USER_MESSAGE . ' >&2; exit 1');
});

it('prepares the sandbox in order: lock out yak, end its logins, then mark it ready as the last line', function () {
    $script = SandboxShellUser::prepareScript('Yak', 'yak@noreply.github.com');
    $lines = array_values(array_filter(explode("\n", trim($script))));

    expect(strpos($script, 'systemctl reload ssh'))->toBeLessThan(strpos($script, "pkill -HUP -f '^sshd(-session)?: yak(@| \\[)'"))
        ->and(strpos($script, 'pkill'))->toBeLessThan(strpos($script, 'stamp=/run/yak-acl-heal-stamp'))
        ->and(end($lines))->toBe('touch /etc/yak/shell-user-ready')
        ->and($script)->toContain('flock 9')
        ->toContain('setpriv --reuid=yak --regid=yak --init-groups rm -f /home/yak/.ssh/authorized_keys /home/yak/.ssh/authorized_keys2')
        ->toContain('setpriv --reuid=dev --regid=dev --init-groups rm -f /home/dev/.ssh/authorized_keys /home/dev/.ssh/authorized_keys2')
        ->toContain('systemctl try-reload-or-restart ssh || systemctl try-reload-or-restart sshd')
        ->not->toContain('if ! cmp -s "$tmp" "$conf"; then' . "\n" . '    mv -f "$tmp" "$conf"' . "\n" . '    sshd -t || { rm -f "$conf"; exit 1; }' . "\n" . '    systemctl')
        ->toContain('apt-get update -qq </dev/null')
        ->toContain('apt-get install -y -qq acl </dev/null')
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd-session: yak@pts/0'))->toBe(1)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd: yak [priv]'))->toBe(1)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'incus exec box -- sudo -u yak sh'))->toBe(0)
        ->and(preg_match('/^sshd(-session)?: yak(@| \[)/', 'sshd: dev@pts/0'))->toBe(0);
});

it('stops before the ready marker when the agent sign-ins are not owner-only, and the owner-only steps stop on the first error', function () {
    $script = SandboxShellUser::prepareScript('Yak', 'yak@noreply.github.com');

    expect($script)->toContain("sh -c 'set -e\nchmod o-w /home/yak")
        ->toContain('for entry in /home/yak/.config /home/yak/.config/yak /home/yak/.ssh; do')
        ->toContain('"$(stat -c %a "$entry")" != 700')
        ->toContain('/home/yak/.gitconfig is not owner-only')
        ->and(strpos($script, 'for entry in /home/yak/.config /home/yak/.config/yak /home/yak/.ssh; do'))
        ->toBeGreaterThan(strpos($script, 'setpriv --reuid=yak --regid=yak --init-groups sh -c'))
        ->and(strpos($script, '/home/yak/.gitconfig is not owner-only'))
        ->toBeLessThan(strpos($script, 'touch /etc/yak/shell-user-ready'));
});

it('makes the sandbox ready for dev: no sudo or docker, sign-ins closed, ACLs that keep 0600 files owner-only', function () {
    config()->set('yak.sandbox.workspace_path', '/srv/code');
    $script = SandboxShellUser::prepareScript('Yak', 'yak@noreply.github.com');

    expect($script)->toContain('useradd -m -u 1002 -s /bin/bash dev')
        ->toContain('gpasswd -d dev "$group"')
        ->toContain('/home/yak/.claude-*')
        ->toContain('chmod 700 "$entry"')
        ->toContain('chmod 600 /home/yak/.gitconfig')
        ->toContain('setfacl -m u:dev:--x /home/yak')
        ->toContain("'/srv/code' '/home/yak/extras'")
        ->toContain('d:u:dev:rwX,d:u:yak:rwX')
        ->toContain('-perm -g+r ! -perm -g+w')
        ->toContain('chmod g+rwX {} +')
        ->toContain('PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright')
        ->toContain("git config --global --add safe.directory '*'")
        ->not->toContain('NOPASSWD')
        ->not->toContain('/workspace')
        ->not->toContain('yak-shell-cg');
});

it('prepares a sandbox without the marker and leaves a prepared one alone', function () {
    $thread = sshKeysRunningThread();
    $sandboxes = app(SandboxManager::class);

    SandboxShellUser::ensureReady($sandboxes, $thread);
    expect($sandboxes->calls)->toHaveCount(1);

    $sandboxes->calls = [];
    $sandboxes->queueExecResult(Process::result('', '', 1));
    SandboxShellUser::ensureReady($sandboxes, $thread);
    expect($sandboxes->calls)->toHaveCount(2)
        ->and($sandboxes->calls[1]['arguments']['command'][2])->toContain(base64_encode(SandboxShellUser::prepareScript((string) config('yak.git_user_name', 'Yak'), (string) config('yak.git_user_email', 'yak@noreply.github.com'))));
});

it('refuses a sandbox that could not be prepared', function () {
    $thread = sshKeysRunningThread();
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result('', '', 1));
    $sandboxes->queueExecResult(Process::result('', 'E: no network', 100));

    expect(fn () => SandboxShellUser::ensureReady($sandboxes, $thread))->toThrow(RuntimeException::class, 'E: no network');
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

it('keeps a terminal key out of the cache when the write fails', function () {
    Queue::fake();
    $thread = sshKeysRunningThread();
    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));
    $keys = app(SandboxAuthorizedKeys::class);

    expect(fn () => $keys->addEphemeral($thread, ephemeralKey(), 60))->toThrow(ShellNotReady::class);

    app(SandboxManager::class)->calls = [];
    $keys->sync($thread);
    expect(writtenContent($thread))->not->toContain('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA');
    expect(Cache::get('ssh:ephemeral:' . $thread->id))->toBeNull();
});

it('goes on revoking the other sandboxes when one of them cannot be written', function () {
    Queue::fake();
    $failing = sshKeysRunningThread();
    $other = sshKeysRunningThread();
    $keys = app(SandboxAuthorizedKeys::class);
    $keys->addEphemeral($failing, ephemeralKey(), 60);
    $keys->addEphemeral($other, ephemeralKey(), 60);
    app(SandboxManager::class)->calls = [];
    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));

    $this->travel(120)->seconds();
    $keys->sweep();

    expect(array_column(app(SandboxManager::class)->calls, 'threadId'))->toContain($other->id)
        ->and(Cache::get('ssh:ephemeral:' . $failing->id))->not->toBeNull()
        ->and(Cache::get('ssh:ephemeral:' . $other->id))->toBeNull();

    $keys->sweep();
    expect(Cache::get('ssh:ephemeral:' . $failing->id))->toBeNull();
});

it('answers waiting while the sandbox is being prepared, over ssh and for the terminal', function () {
    config()->set('app.url', 'https://yak.example.test');
    Queue::fake();
    $thread = sshKeysRunningThread(['sandbox_container' => 'yak-thread-prep']);
    Cache::forget(SandboxShellUser::readyCacheKey($thread));

    $terminal = app(TerminalSessions::class)->open(User::factory()->create(), $thread, 'https://yak.example.test');
    expect($terminal->outcome)->toBe(TerminalSessionResult::WAITING);
    Queue::assertPushed(PrepareShellUserJob::class);

    app(SandboxManager::class)->queueExecResult(Process::result('', '', SandboxShellUser::NOT_READY));
    $wake = app(SshWake::class)->handle($thread);
    expect($wake->state)->toBe('waiting')->and($wake->message)->toBe('The sandbox is being prepared.');
});

it('never runs the workspace or home steps as root over folders a user owns', function () {
    $script = SandboxShellUser::prepareScript('Yak', 'yak@noreply.github.com') . SandboxShellUser::healScript();

    expect($script)->toContain('for owner in yak dev')
        ->toContain('setpriv --reuid="$owner" --regid="$owner" --init-groups sh -c')
        ->toContain('-user "$owner"')
        ->not->toContain('setfacl -R')
        ->toContain("sh -c 'set -e\nchmod o-w /home/yak\nsetfacl -m u:dev:--x /home/yak")
        ->and(preg_match('/^find /m', $script))->toBe(0);
});

it('heals only what changed since the last pass and walks the whole tree once per boot', function () {
    $script = SandboxShellUser::healScript();

    expect($script)->toContain('-cnewer "$stamp"')
        ->toContain('/run/yak-acl-heal-stamp')
        ->toContain('mv -f "$fresh" "$stamp"');
});
