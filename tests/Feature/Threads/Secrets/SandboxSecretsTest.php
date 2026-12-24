<?php

use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\GrantThreadSecretJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadSecretSandbox;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Secrets\SandboxSecrets;
use App\Services\Threads\Secrets\SecretAuthority;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\Secrets\ThreadSecrets;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    app()->bind(SandboxManager::class, IncusThreadSandboxManager::class);
    app()->instance(SecretAuthority::class, Mockery::mock(SecretAuthority::class, ['certificate' => "-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----"]));
    $this->thread = Thread::factory()->create(['sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Running]);
    $this->scripts = [];
    $this->sandbox = function (int $exitCode = 0, bool $isEmpty = false): void {
        Process::fake([
            '*check-commits*' => Process::result(exitCode: $isEmpty ? 1 : 0),
            '*bash -s*' => function ($process) use ($exitCode) {
                $this->scripts[] = (string) $process->input;

                return Process::result(errorOutput: 'cannot write real-key-123456', exitCode: $exitCode);
            },
            '*' => Process::result('2: eth0    inet 10.100.0.9/24 brd 10.100.0.255 scope global eth0'),
        ]);
    };
    $this->file = function (string $script, string $name): string {
        preg_match("#printf %s '([^']*)' \\| base64 -d > /run/yak-secrets/\\.new\n(?:.*\n){2}mv -f /run/yak-secrets/\\.new /run/yak-secrets/" . preg_quote($name) . "\n#", $script, $match);

        return (string) base64_decode($match[1] ?? '');
    };
});

it('writes a stand-in for a hidden key and the way to the proxy, once', function () {
    ($this->sandbox)();
    $secret = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id]);

    app(SandboxSecrets::class)->sync($this->thread);
    app(SandboxSecrets::class)->sync($this->thread);

    expect($this->scripts)->toHaveCount(1);
    $environment = ($this->file)($this->scripts[0], 'env');
    expect($environment)->toContain('export POSTMARK_TEST_KEY=' . "'" . ThreadSecrets::placeholder($secret, 'yak-thread-1') . "'")
        ->toContain('NODE_EXTRA_CA_CERTS')
        ->not->toContain('real-key')
        ->and(($this->file)($this->scripts[0], 'values.json'))->toBe('[]')
        ->and($this->scripts[0])->toContain(base64_encode("10.100.0.1 api.postmarkapp.com # yak-secrets\n"))
        ->toContain('-d 10.100.0.1/32 -p tcp --dport 443 -j DNAT --to-destination 10.100.0.1:8787')
        ->and(ThreadSecretSandbox::query()->sole()->only('container', 'container_ip'))->toBe(['container' => 'yak-thread-1', 'container_ip' => '10.100.0.9']);
    Process::assertNotRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'yaksec-'));
});

it('writes a visible key and what must be recognised of it', function () {
    ($this->sandbox)();
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'value' => "-----BEGIN KEY-----\nfirst+line/of==key\nshort\n-----END KEY-----\n", 'username' => "o'brien"]);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'variable' => 'WORD', 'value' => 'assistant']);

    app(SandboxSecrets::class)->sync($this->thread);

    expect(($this->file)($this->scripts[0], 'env'))->toContain("first+line/of==key\nshort")->toContain("export POSTMARK_TEST_KEY_USERNAME='o'\\''brien'")->not->toContain('CA_CERTS')
        ->and(($this->file)($this->scripts[0], 'patterns'))->toBe("first+line/of==key\n")
        ->and(json_decode(($this->file)($this->scripts[0], 'values.json')))->toContain('first+line/of==key')->not->toContain('assistant')
        ->and($this->scripts[0])->not->toContain('iptables')->toContain('/hooks/pre-push');
});

it('keeps a visible key of a private thread out of every file of a public sub-thread', function () {
    ($this->sandbox)();
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'sandbox_container' => 'yak-thread-2', 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::query()->withoutGlobalScopes()->whereKey($child->id)->update(['has_public_repo_limits' => true]);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);

    app(SandboxSecrets::class)->sync($child);

    foreach (['env', 'values.json', 'patterns'] as $file) {
        expect(($this->file)($this->scripts[0], $file))->not->toContain('real-key');
    }
});

it('takes a removed key out and still recognises a visible one', function () {
    ($this->sandbox)();
    $secret = ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);
    app(SandboxSecrets::class)->sync($this->thread);

    app(ThreadSecrets::class)->end($secret, null);
    app(SandboxSecrets::class)->ensureFamily($this->thread->id);

    expect($this->scripts)->toHaveCount(2)
        ->and(($this->file)($this->scripts[1], 'env'))->not->toContain('POSTMARK')
        ->and(($this->file)($this->scripts[1], 'patterns'))->toBe("real-key-123456\n");
});

it('writes again after the sandbox started again', function () {
    ($this->sandbox)();
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id]);
    app(SandboxSecrets::class)->sync($this->thread);

    SandboxSecrets::forget($this->thread);
    app(SandboxSecrets::class)->sync($this->thread);

    expect($this->scripts)->toHaveCount(2);
});

it('writes again after a restart that Yak did not start itself', function () {
    ($this->sandbox)();
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id]);
    app(SandboxSecrets::class)->sync($this->thread);

    ($this->sandbox)(isEmpty: true);
    app(SandboxSecrets::class)->sync($this->thread);

    expect($this->scripts)->toHaveCount(2);
});

it('forgets what a sandbox holds when Yak starts it', function () {
    ThreadSecretSandbox::query()->create(['thread_id' => $this->thread->id, 'container' => 'yak-thread-1', 'container_ip' => '10.100.0.9', 'fingerprint' => 'x']);
    Process::fake(['*' => Process::result('2: eth0    inet 10.100.0.9/24 brd 10.100.0.255 scope global eth0')]);
    Repository::factory()->create(['slug' => $this->thread->repo]);

    app(IncusThreadSandboxManager::class)->start($this->thread);

    expect(ThreadSecretSandbox::query()->count())->toBe(0);
});

it('brings an approved key into the sandboxes that run', function () {
    ($this->sandbox)();
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'sandbox_container' => 'yak-thread-2', 'sandbox_state' => ThreadSandboxState::Running]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $child->id]);
    $card->forceFill(['approval' => ['source' => 'paste', 'hosts' => $card->hosts, 'audience' => 'person', 'value' => 'real-key-123456']])->save();
    $run = ActionRun::factory()->create(['subject_type' => $child->getMorphClass(), 'subject_id' => $child->id, 'kind' => $card->runKind(), 'status' => 'pending']);

    (new GrantThreadSecretJob($run->id, $card->id))->handle();

    expect($this->scripts)->toHaveCount(2)
        ->and(ThreadSecretSandbox::query()->pluck('container')->all())->toEqualCanonicalizing(['yak-thread-1', 'yak-thread-2']);
});

it('leaves a sandbox alone that sleeps or never had a key', function (Closure $prepare) {
    ($this->sandbox)();
    $prepare($this->thread);

    app(SandboxSecrets::class)->sync($this->thread);

    Process::assertNothingRan();
})->with([
    'no key' => [fn () => null],
    'asleep' => [function (Thread $thread) {
        ThreadSecret::factory()->create(['root_thread_id' => $thread->id]);
        $thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    }],
]);

it('does not record keys that did not arrive, and keeps them out of the error', function () {
    ($this->sandbox)(1);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);

    expect(fn () => app(SandboxSecrets::class)->sync($this->thread))->toThrow(fn (RuntimeException $failure) => expect($failure->getMessage())->toContain('cannot write')->not->toContain('real-key'))
        ->and(ThreadSecretSandbox::query()->count())->toBe(0);
});

it('checks the commits that a push of Claude names, whatever is checked out', function () {
    $root = sys_get_temp_dir() . '/yak-hook-' . uniqid();
    $script = SandboxSecrets::script([], ['real-key-123456'], 'yak-thread-1', null, 'http://10.100.0.1:8787', ['/workspace']);
    preg_match("#printf %s '([^']*)' \\| base64 -d > '/workspace'/\\.git/hooks/pre-push#", $script, $hook);
    $git = fn (string ...$arguments) => Process::path("{$root}/work")->run(['git', '-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', ...$arguments]);

    try {
        File::makeDirectory("{$root}/work", recursive: true);
        Process::run(['git', 'init', '-q', '--bare', "{$root}/remote.git"])->throw();
        $git('init', '-q', '-b', 'main')->throw();
        $git('remote', 'add', 'origin', "{$root}/remote.git")->throw();
        $git('commit', '-q', '--allow-empty', '-m', 'clean')->throw();
        $git('switch', '-q', '-c', 'feature')->throw();
        file_put_contents("{$root}/work/notes.txt", 'key: real-key-123456');
        $git('add', '-A')->throw();
        $git('commit', '-q', '-m', 'notes')->throw();
        file_put_contents("{$root}/patterns", ($this->file)($script, 'patterns'));
        file_put_contents("{$root}/check-commits", str_replace('/run/yak-secrets', $root, ($this->file)($script, 'check-commits')));
        file_put_contents("{$root}/work/.git/hooks/pre-push", str_replace('/run/yak-secrets', $root, (string) base64_decode($hook[1] ?? '')));
        chmod("{$root}/work/.git/hooks/pre-push", 0755);
        // As Yak's own pushes run it: for HEAD, or for a branch that they name.
        $check = fn (string ...$commits): ?int => $git('-c', "alias.yak-check-commits=!bash {$root}/check-commits", 'yak-check-commits', ...$commits)->exitCode();
        expect($check())->toBe(SandboxSecrets::KEY_IN_COMMIT)->and($check('main'))->toBe(0)->and($check('missing'))->not->toBe(0);

        expect($git('push', 'origin', 'main')->successful())->toBeTrue('the key is only on the branch that is checked out')
            ->and($git('push', 'origin', 'feature')->errorOutput())->toContain('A commit holds a key');

        $git('switch', '-q', 'main')->throw();
        expect($check())->toBe(0)->and($check('feature'))->toBe(SandboxSecrets::KEY_IN_COMMIT);
        $push = $git('push', 'origin', 'feature');
        expect($push->successful())->toBeFalse()
            ->and($push->errorOutput())->toContain('A commit holds a key')
            ->and($git('push', 'origin', 'main:copy', 'feature:feature')->successful())->toBeFalse()
            ->and($git('push', 'origin', 'main:copy')->successful())->toBeTrue()
            ->and($git('push', 'origin', '--delete', 'copy')->successful())->toBeTrue()
            ->and($git('ls-remote', '--heads', 'origin')->output())->toContain('refs/heads/main')->not->toContain('feature');
    } finally {
        File::deleteDirectory($root);
    }
});

it('stops a push that the check refuses or that cannot be checked', function (int $exitCode, bool $isRefused) {
    ($this->sandbox)();
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);
    $git = function (array $arguments) use ($exitCode) {
        expect($arguments[1])->toContain('/run/yak-secrets/check-commits');

        return Process::fake(['*' => Process::result(errorOutput: 'A commit holds a key', exitCode: $exitCode)])->run('git');
    };

    $refusal = app(SecretPushGuard::class)->refusal($this->thread, $git);

    expect($refusal !== null)->toBe($isRefused);
})->with(['clean' => [0, false], 'a key in a commit' => [3, true], 'no check in the sandbox' => [127, true]]);

it('checks no push of a thread without a visible key', function () {
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id]);

    expect(app(SecretPushGuard::class)->refusal($this->thread, fn () => throw new LogicException('no check')))->toBeNull();
});

it('takes only a real certificate from the broker', function (int $status, string $body, bool $isTaken) {
    app()->forgetInstance(SecretAuthority::class);
    Http::preventStrayRequests();
    Http::fake(['10.100.0.1:8787/yak-secrets/ca.pem' => Http::response($body, $status)]);

    expect((new SecretAuthority)->certificate() !== null)->toBe($isTaken);
})->with([
    'an old broker' => [404, '{"error":"path not allowed"}', false],
    'something else' => [200, "-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----", false],
    'a certificate' => [200, function () {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'Yak'], $key), null, $key, 1), $certificate);

        return $certificate;
    }, true],
]);
