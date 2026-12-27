<?php

use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\GrantThreadSecretJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadSecretSandbox;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Secrets\SandboxSecrets;
use App\Services\Threads\Secrets\SecretAuthority;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\Secrets\SecretValue;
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

it('writes the keys to the server that the sandbox runs on', function () {
    ($this->sandbox)();
    $this->partialMock(SandboxServers::class, fn ($servers) => $servers->shouldReceive('isReachable')->andReturnTrue());
    $this->thread->forceFill(['sandbox_host' => 'runner-1'])->save();
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);

    app(SandboxSecrets::class)->sync($this->thread);

    $isScript = fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'bash -s');
    Process::assertRan(fn ($process): bool => $isScript($process) && str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'runner-1:yak-thread-1'));
});

it('writes a visible key, and the hooks that check a push for it', function () {
    ($this->sandbox)();
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'also' => [['variable' => 'POSTMARK_USER', 'value' => "o'brien", 'isSecret' => false]]]);

    app(SandboxSecrets::class)->sync($this->thread);

    expect(($this->file)($this->scripts[0], 'env'))->toContain("export POSTMARK_TEST_KEY='real-key-123456'")->toContain("export POSTMARK_USER='o'\\''brien'")->toContain('core.hooksPath')->not->toContain('CA_CERTS')
        ->and($this->scripts[0])->not->toContain('iptables')->not->toContain('/workspace');
});

it('recognises a key, but not what also stands in ordinary text', function (string $value, array $patterns, array $notInOutput = []) {
    $script = SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787');
    $recognised = json_decode(($this->file)($script, 'values.json'));

    expect(array_values(array_filter(explode("\n", ($this->file)($script, 'patterns')))))->toBe($patterns)
        ->and(array_diff($patterns, $recognised))->toBe([])
        ->and(array_intersect($notInOutput, $recognised))->toBe([]);
})->with([
    'a key' => ['real-key-123456', ['real-key-123456']],
    'an app password of letters only' => ['abcdefghijklmnop', ['abcdefghijklmnop']],
    'an app password as it is shown' => ['abcd efgh ijkl mnop', ['abcd efgh ijkl mnop']],
    'words with underscores' => ['correct_horse_battery', ['correct_horse_battery']],
    'a plain word' => ['assistant', []],
    'too short' => ['a1b2c3', []],
    'a private key' => ["-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW\nQyNTUxOQAAACBQ\n-----END OPENSSH PRIVATE KEY-----\n", ['b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW']],
    'a short password in a file' => ["host: db.example.com\nuser: reports\npassword: 'hunter22!'\n", ['hunter22!'], ['host: db.example.com', 'db.example.com']],
    'a quoted password with spaces' => ["user: reports\npass: \"two words, 1 sign;\"\n", ['two words, 1 sign;']],
    'a password without quotes' => ["user: reports\npwd = hunter22! # the old one\n", ['hunter22! # the old one', 'hunter22!']],
    'two passwords on one line' => ["Host=db;Password=hunter22!;Token=second-half-2;Database=x\nend", ['hunter22!;Token=second-half-2;Database=x', 'second-half-2;Database=x', 'hunter22!', 'second-half-2']],
    'a password with a separator in it' => ["user: reports\npwd: ab;cd,12345 # old\n", ['ab;cd,12345 # old', 'ab;cd,12345']],
    'a login in an address above a named key' => ["DATABASE_URL=postgres://app:hunter2horse@db.example.com/app\nAPP_KEY=short-key-1\n", ['short-key-1', 'hunter2horse'], ['db.example.com']],
    'an address with a login above a plain line' => ["mysql://app:hunter2horse@db.example.com/app\nsecond-half-2", ['mysql://app:hunter2horse@db.example.com/app', 'second-half-2', 'hunter2horse']],
    'an address with a login' => ['mysql://app:hunter2horse@db.example.com/app', ['mysql://app:hunter2horse@db.example.com/app', 'hunter2horse'], ['db.example.com']],
    'an escaped slash in JSON' => ["{\n  \"material\": \"AbCdEfGhIjKlMnOpQrSt1\\/UvWxYz\"\n}", ['AbCdEfGhIjKlMnOpQrSt1', 'AbCdEfGhIjKlMnOpQrSt1/UvWxYz']],
    'a connection string' => ['Server=db.example.com;User=app;Password=hunter22!;Encrypt=true', ['Server=db.example.com;User=app;Password=hunter22!;Encrypt=true', 'hunter22!;Encrypt=true', 'hunter22!'], ['db.example.com']],
    'a connection string with an & in the password' => ['User=app;Password=ab&cd12345;Encrypt=true', ['User=app;Password=ab&cd12345;Encrypt=true', 'ab&cd12345;Encrypt=true', 'ab&cd12345']],
    'a password in a query' => ['jdbc:postgresql://db/app?user=app&password=hunter22!&ssl=true', ['jdbc:postgresql://db/app?user=app&password=hunter22!&ssl=true', 'hunter22!&ssl=true', 'hunter22!']],
    'JSON on one line' => ['{"user":"app","password":"hunter22!","port":5432}', ['{"user":"app","password":"hunter22!","port":5432}', 'hunter22!']],
    'an escaped slash in JSON on one line' => ['{"secret":"wJalr\/K7MDENG"}', ['{"secret":"wJalr\/K7MDENG"}', 'wJalr\/K7MDENG', 'wJalr/K7MDENG']],
    'other escaped signs in JSON' => ['{"password":"ab\"cd\u0026ef12"}', ['{"password":"ab\"cd\u0026ef12"}', 'ab\"cd\u0026ef12', 'ab"cd&ef12']],
    'an address in JSON' => ['{"url":"mysql:\/\/app:hunter2horse@db"}', ['{"url":"mysql:\/\/app:hunter2horse@db"}', 'hunter2horse']],
    'a Docker config' => ['{"auths":{"ghcr.io":{"auth":"c2FtOmh1bnRlcjIyMg=="}}}', ['{"auths":{"ghcr.io":{"auth":"c2FtOmh1bnRlcjIyMg=="}}}', 'c2FtOmh1bnRlcjIyMg==', 'sam:hunter222', 'hunter222'], ['ghcr.io']],
    'an .npmrc' => ["registry=https://npm.example.com/\n//npm.example.com/:username=sam\n//npm.example.com/:_password=aHVudGVyMjIyIQ==\n", ['aHVudGVyMjIyIQ==', 'hunter222!'], ['npm.example.com']],
    'a password under the name auth' => ["APP_KEY=short-key-1\nREDIS_AUTH=hunter22!\nGCP_AUTH=service_account\nSMTP_AUTH=cram-md5", ['short-key-1', 'hunter22!'], ['service_account', 'cram-md5']],
    'a token of three parts under the name auth' => ["APP_KEY=short-key-1\nauth: eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiI0MiIsIm4iOjF9.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P", ['eyJzdWIiOiI0MiIsIm4iOjF9', 'dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P', 'short-key-1', 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiI0MiIsIm4iOjF9.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P'], ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9']],
    'a key file in base64 that names its method' => ['eyJhbGciOiJIUzI1NiIsImt0eSI6Im9jdCIsImsiOiJjMlZqY21WMCJ9', ['eyJhbGciOiJIUzI1NiIsImt0eSI6Im9jdCIsImsiOiJjMlZqY21WMCJ9', '{"alg":"HS256","kty":"oct","k":"c2VjcmV0"}']],
    'a long value under any name' => ["DEBUG=1\nDEPLOY=aB3dE5gH7jK9mN1pQ3sT5v==", ['DEPLOY=aB3dE5gH7jK9mN1pQ3sT5v==', 'aB3dE5gH7jK9mN1pQ3sT5v==']],
    'a long value under a name in upper case' => ["DEPLOY=0a1b2c3d4e5f60718293a4b5c6d7e8f9\nsecond-half-2", ['DEPLOY=0a1b2c3d4e5f60718293a4b5c6d7e8f9', 'second-half-2', '0a1b2c3d4e5f60718293a4b5c6d7e8f9']],
    'a long value with an ending under a name in upper case' => ["DEPLOY=aB3dE5gH7jK9mN1pQ3sT5v==\nsecond-half-2", ['DEPLOY=aB3dE5gH7jK9mN1pQ3sT5v==', 'second-half-2', 'aB3dE5gH7jK9mN1pQ3sT5v==']],
    'a long value above a line that nothing announces' => ["deploy=0a1b2c3d4e5f60718293a4b5c6d7e8f9\nsecond-half-2", ['deploy=0a1b2c3d4e5f60718293a4b5c6d7e8f9', 'second-half-2', '0a1b2c3d4e5f60718293a4b5c6d7e8f9']],
    'a token in an .env' => ["DEBUG=1\nJWT_KEY=eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiI0MiIsIm4iOjF9.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P", ['eyJzdWIiOiI0MiIsIm4iOjF9', 'dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P', 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiI0MiIsIm4iOjF9.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P'], ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9', 'JWT_KEY=eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9']],
    'a password of words under the name auth' => ["APP_KEY=short-key-1\nREDIS_AUTH=correct-horse-battery \r", ['short-key-1', 'correct-horse-battery']],
    'a password under the name auth beside others' => ["APP_KEY=short-key-1\n{auth: hunter22!, db: 1}", ['short-key-1', 'hunter22!, db: 1}', 'hunter22!,', 'hunter22!']],
    'a way to sign in beside others' => ["APP_KEY=short-key-1\n{auth: scram-sha-256, db: 1}", ['short-key-1', 'scram-sha-256, db: 1}'], ['scram-sha-256,']],
    'a quoted password under the name auth' => ["APP_KEY=short-key-1\n\"auth\": \"ab\\\"cd12345\"", ['short-key-1', 'ab\\"cd12345', 'ab"cd12345']],
    'ordinary text behind the word password' => ["APP_KEY=short-key-1\n# give a password authentication-method-2 accepts", ['short-key-1'], ['authentication-method-2']],
    'a way to sign in above a password' => ["smtp_auth=cram-md5\nsecond-half-2", ['smtp_auth=cram-md5', 'second-half-2']],
    'a password with a backslash at the end' => ['{"password":"hunter22\\\\"}', ['{"password":"hunter22\\\\"}', 'hunter22\\\\', 'hunter22\\']],
    'a quoted password with a backslash at the end' => ['PASSWORD="hunter22\\"', ['PASSWORD="hunter22\\"', 'hunter22\\']],
    'an escaped slash beside a percent sign' => ['{"password":"ab\\/cd%40ef"}', ['{"password":"ab\\/cd%40ef"}', 'ab\\/cd%40ef', 'ab/cd%40ef', '{"password":"ab\\/cd@ef"}', 'ab\\/cd@ef', 'ab/cd@ef']],
    'a token of three parts' => ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P', ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P'], ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9']],
    'an encoded password in an address' => ['mysql://app:hunter%4022%21@db', ['mysql://app:hunter%4022%21@db', 'hunter%4022%21', 'mysql://app:hunter@22!@db', 'hunter@22!']],
    'an encoded line break' => ['mysql://app:hunter22%0A%0A@db', ['mysql://app:hunter22%0A%0A@db', 'hunter22%0A%0A']],
    'an address without a login' => ["url: https://db.example.com:8443/users/@me\ntoken: second-half-2", ['second-half-2']],
    'a name whose value is too short' => ["token: abc\nsecond-half-2", ['token: abc', 'second-half-2']],
    'lines with the line end of an old Mac' => ["first-half-1\rsecond-half-2", ['first-half-1', 'second-half-2']],
    'lines that nothing announces' => ["first-half-1\nsecond-half-2", ['first-half-1', 'second-half-2']],
    'a kubeconfig' => ["apiVersion: v1\nkind: Config\nclusters:\n- cluster:\n    server: https://kubernetes.default.svc.cluster.local:6443\ncurrent-context: production-cluster-admin\nusers:\n- user:\n    token: eyJhbGciOiJSUzI1NiIsImtpZCI6IjEifQ.eyJpc3MiOiJrdWJlcm5ldGVzL3NlcnZpY2VhY2NvdW50In0\n", ['eyJpc3MiOiJrdWJlcm5ldGVzL3NlcnZpY2VhY2NvdW50In0', 'eyJhbGciOiJSUzI1NiIsImtpZCI6IjEifQ.eyJpc3MiOiJrdWJlcm5ldGVzL3NlcnZpY2VhY2NvdW50In0'], ['apiVersion: v1', 'kind: Config', 'clusters:', 'eyJhbGciOiJSUzI1NiIsImtpZCI6IjEifQ']],
]);

it('recognises a private key in JSON as the lines of its file', function (int $flags) {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    $json = json_encode(['type' => 'service_account', 'project_id' => 'example-project', 'private_key' => $pem, 'client_email' => 'app@example.com'], $flags);

    $script = SandboxSecrets::script([], [$json], 'yak-thread-1', null, 'http://10.100.0.1:8787');
    $patterns = array_filter(explode("\n", ($this->file)($script, 'patterns')));
    $lines = array_slice(explode("\n", trim($pem)), 1, -2);

    expect(array_diff($lines, $patterns))->toBe([])
        ->and(array_diff($lines, json_decode(($this->file)($script, 'values.json'))))->toBe([])
        ->and(array_filter($patterns, fn (string $pattern): bool => str_contains($pattern, '-----BEGIN') && strlen($pattern) < 100))->toBe([], 'every private key starts like that');
})->with(['on several lines' => [JSON_PRETTY_PRINT], 'on one line' => [0]]);

it('recognises the keys of a file that JSON holds as one text', function (int $flags) {
    $json = json_encode(['name' => 'app', 'env' => "APP_PASSWORD=hunter22!\nREDIS_AUTH=correct-horse-battery\nDEBUG=1\n", 'npmrc' => "//npm.example.com/:_auth=c2FtOmh1bnRlcjIyMg==\nregistry=x\n"], $flags);

    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$json], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect(array_diff(['hunter22!', 'correct-horse-battery', 'c2FtOmh1bnRlcjIyMg==', 'hunter222'], $patterns))->toBe([]);
})->with(['on several lines' => [JSON_PRETTY_PRINT], 'on one line' => [0]]);

it('recognises the longest key that a person can share', function () {
    $key = str_repeat('ab\\/', 4000);

    $patterns = ($this->file)(SandboxSecrets::script([], ['{"password":"' . $key . '"}'], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns');

    expect(explode("\n", $patterns))->toContain($key, str_repeat('ab/', 4000));
});

it('recognises a file that a key holds in base64', function (string $name) {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    $value = "kind: Secret\ndata:\n  {$name}: " . base64_encode($pem) . "\n  .env: " . base64_encode("DEBUG=1\nAPP_PASSWORD=hunter22!\nDB_URL=mysql://app:second-pass-2@db\n") . "\n";

    $script = SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787');
    $expected = [...array_slice(explode("\n", trim($pem)), 1, -2), 'hunter22!', 'second-pass-2'];

    expect(array_diff($expected, explode("\n", ($this->file)($script, 'patterns'))))->toBe([])
        ->and(array_diff($expected, json_decode(($this->file)($script, 'values.json'))))->toBe([]);
})->with(['a Secret' => ['tls.key'], 'a kubeconfig' => ['client-key-data']]);

it('leaves out the ordinary lines of a file beside a key', function () {
    $files = array_map(base64_encode(...), ["listen 80;\nserver_name example.com;\n", "debug: true\nlog_level: info\n", '{"debug":true,"level":"info"}', 'note: an ordinary line 1']);
    $value = "kind: Secret\ndata:\n  note.txt: {$files[3]}\n  nginx.conf: {$files[0]}\n  config.yaml: {$files[1]}\n  config.json: {$files[2]}\n  password: " . base64_encode('hunter222!') . "\n";

    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect(array_intersect($patterns, ['listen 80;', 'server_name example.com;', 'debug: true', 'log_level: info', '{"debug":true,"level":"info"}', 'note: an ordinary line 1', 'an ordinary line 1']))->toBe([])
        ->and($patterns)->toContain('hunter222!');
});

it('recognises every line of a file that is the key itself, or that a name announces', function (string $value) {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-half-1', 'second-half-2');
})->with([
    'the key itself' => [base64_encode("first-half-1\nsecond-half-2\n")],
    'the key itself on several lines' => [chunk_split(base64_encode("first-half-1\nsecond-half-2\n"), 20, "\n")],
    'a name' => ["kind: Secret\ndata:\n  app.key: " . base64_encode("first-half-1\nsecond-half-2\n")],
]);

it('recognises the passwords in the files of a program that signs in', function (string $name, string $content, array $expected) {
    $inSecret = "kind: Secret\ndata:\n  {$name}: " . base64_encode($content) . "\n";
    $patterns = fn (string $value): array => explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect(array_diff($expected, $patterns($inSecret)))->toBe([])
        ->and(array_diff($expected, $patterns($content)))->toBe([])
        ->and(array_keys($patterns($content), '', true))->toBe([count($patterns($content)) - 1], 'an empty line matches every commit');
})->with([
    'a .netrc' => ['.netrc', "machine git.example.com\n  login sam\n  password hunter22!\nmachine b.example.com login sam password second-pass-2\n", ['hunter22!', 'second-pass-2']],
    'a .pgpass' => ['.pgpass', "db.example.com:5432:app:sam:hunter22!\n*:*:*:sam:second-pass-2\n", ['hunter22!', 'second-pass-2']],
    'a .netrc with quotes and an account' => ['.netrc', "machine git.example.com # the old one\n  account team login sam password \"two words, \\\"1\\\"\"\ndefault login sam password second-pass-2\n", ['two words, "1"', 'second-pass-2']],
    'a .netrc with a quote in a password' => ['.netrc', "machine a.example.com login sam password \"hunter22\nmachine b.example.com login sam password \"\n\nx\"\nmachine c.example.com login sam password third\"pass-3\n", ['"hunter22', 'third"pass-3']],
    'a .pgpass with spaces, a colon and Windows line ends' => ['.pgpass', "db.example.com:5432:my app:sam\\:x:hunter\\:22 b!\r\n*:*:*:*:second-pass-2\r\n", ['hunter:22 b!', 'second-pass-2']],
    'a redis.conf' => ['redis.conf', "maxmemory 100mb\n# requirepass foobared-old\nrequirepass hunter222!\nmasterauth \"second pass-2\"\n", ['hunter222!', 'second pass-2']],
    'a redis.conf with escaped signs' => ['redis.conf', "requirepass \"two words, \\\"1\\\"\\x21\"\nmasterauth 'it\\'s-pass-2'\n", ['two words, "1"!', "it's-pass-2"]],
    'a redis.conf with users' => ['redis.conf', "requirepass hunter222!\nuser alice on >second-pass-2 >third-pass-3 ~* +@all\n", ['hunter222!', 'second-pass-2', 'third-pass-3']],
    'a redis.conf with quoted users' => ['redis.conf', "USER alice on ~a>b >second-pass-2 \">two words, \\\"1\\\"\\x21\" '>it\\'s-pass-3' >\"fourth pass-4\" >'fifth pass-5' +@all\n", ['second-pass-2', 'two words, "1"!', "it's-pass-3", 'fourth pass-4', 'fifth pass-5']],
    'the salts of a wp-config.php' => ['wp-config.php', "define('DB_PASSWORD', 'hunter222!');\ndefine('AUTH_SALT', 'x{ #second-pass-2');\n", ['hunter222!', 'x{ #second-pass-2']],
    'a Maven settings.xml' => ['settings.xml', "<server>\n  <username>sam</username>\n  <password>hunter&amp;222!</password>\n  <my.apiKey>second-pass-2</my.apiKey>\n</server>\n", ['hunter&amp;222!', 'hunter&222!', 'second-pass-2']],
    'XML with CDATA' => ['settings.xml', "<a>\n  <password><![CDATA[hunter<&222!]]></password>\n  <token>\n    <![CDATA[second-pass-2]]>\n  </token>\n  <secret>\n    third-pass-3\n  </secret>\n</a>\n", ['hunter<&222!', 'second-pass-2', 'third-pass-3']],
    'a call with the name in another place' => ['settings.py', "config.set(section, 'DB_PASSWORD', 'hunter222!')\npairs = [('user', 'sam'), ['api_token', \"second-pass-2\"]]\n", ['hunter222!', 'second-pass-2']],
    'a list of arguments' => ['compose.yaml', "environment:\n  DB_PASSWORD: second-pass-2\ncommand: [\"redis-server\", \"--requirepass\", \"hunter222!\"]\n", ['hunter222!', 'second-pass-2']],
    'a call with two names' => ['settings.py', "config.set('credentials', 'password', 'hunter222!')\nport = 5432\n", ['hunter222!']],
    'XML with a name and a value' => ['settings.xml', "<entry>\n  <key>db_password</key>\n  <value>hunter222!</value>\n</entry>\n<property><name>fs.s3a.secret.key</name><value>second-pass-2</value></property>\n", ['hunter222!', 'second-pass-2']],
    'XML with an element named key' => ['settings.xml', "<a>\n  <key>hunter222!</key>\n  <string>note</string>\n</a>\n", ['hunter222!']],
    'a login of two lines' => ['login', "sam-the-user\nhunter222!\n", ['hunter222!']],
    'a wp-config.php' => ['wp-config.php', "<?php\ndefine( 'DB_NAME', 'wordpress' );\ndefine( 'DB_PASSWORD', 'hunter222!' );\nreturn ['password' => 'second-pass-2'];\n", ['hunter222!', 'second-pass-2']],
    'a userlist.txt of PgBouncer' => ['userlist.txt', "\"app\" \"hunter222!\"\n\"sam\" \"second\"\"pass-2\"\n", ['hunter222!', 'second"pass-2']],
    'the login of OpenVPN' => ['auth.txt', "sam-the-user\nhunter222!\n", ['hunter222!']],
    'a login under another name' => ['login.conf', "sam-the-user\nhunter222!\n", ['hunter222!']],
    'a login in a file named pass' => ['pass.txt', "sam-the-user\nhunter222!\n", ['hunter222!']],
    'an .env of one line' => ['.env', 'APP_PASSWORD=hunter222!', ['hunter222!']],
    'a .netrc of one line' => ['.netrc', 'machine git.example.com login sam password hunter222!', ['hunter222!']],
    'a list of passwords' => ['credentials.txt', "first-half-1\nsecond-half-2\n", ['first-half-1', 'second-half-2']],
    'an htpasswd' => ['htpasswd', "sam:\$2y\$05\$abcdefgh\nalex:\$2y\$05\$ijklmnop\n", ['sam:$2y$05$abcdefgh']],
]);

it('recognises a key file in a block of YAML, but not the block beside it', function (string $head, string $end) {
    $value = str_replace("\n", $end, "kind: Secret\npassword: hunter222!\nstringData:\n  {$head}\n    first-half-1\n\n    second-half-2\n  nginx.conf: |\n    listen 80 default;\n");

    $patterns = fn (string $value): array => explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    foreach ([$value, "kind: Secret\ndata:\n  values.yaml: " . base64_encode($value), json_encode(['yaml' => $value]), json_encode(['yaml' => $value], JSON_PRETTY_PRINT)] as $key) {
        expect($patterns($key))->toContain('first-half-1', 'second-half-2', 'hunter222!')->not->toContain('listen 80 default;');
    }
})->with([
    'as it is' => ['app.key: |', "\n"],
    'with signs behind it and quotes' => ['"credentials.txt": >2-  # the old one', "\n"],
    'with Windows line ends' => ['app.key: |-', "\r\n"],
    'under a name for a password' => ['passphrase: |', "\n"],
    'a salt' => ['app-salt: |', "\n"],
    'a login' => ['login: |', "\n"],
    'a login with more in its name' => ['login-db: |', "\n"],
]);

it('still counts a line that nothing announces beside a password in a file', function (string $line) {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["{$line}\nsecond-half-2\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!', 'second-half-2');
})->with(['in a redis.conf' => ['requirepass hunter222!'], 'a salt' => ['APP_SALT=hunter222!']]);

it('reads a block in a list only up to the next name', function () {
    $value = "password: hunter222!\nusers:\n  - password: |\n      first-half-1\n    note: listen 80 default\n    token: short-key-1\n  - app.key: |\n      say \\\"second-half-2\\\"\n";

    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-half-1', 'short-key-1', 'say \\"second-half-2\\"', 'say "second-half-2"')
        ->and(array_filter($patterns, fn (string $pattern): bool => str_contains($pattern, 'listen 80')))->toBe([]);
});

it('recognises one line that a Secret holds in base64', function (string $name, string $content, string $expected) {
    $value = "kind: Secret\npassword: short-key-1\ndata:\n  {$name}: " . base64_encode($content) . "\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain($expected);
})->with([
    'an address' => ['DATABASE_URL', 'mysql://app:hunter222!@db.example.com/app', 'hunter222!'],
    'a login' => ['login-db', 'sam-the-user:hunter222!', 'hunter222!'],
    'a salt' => ['APP_SALT', 'x{ #second-pass-2', 'x{ #second-pass-2'],
    'a password under the name auth' => ['config.ini', 'redis_auth = hunter222!', 'hunter222!'],
    'a .netrc under another name' => ['config', 'machine git.example.com login sam password hunter222!', 'hunter222!'],
]);

it('recognises the values in a plist, but not their names', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["<dict>\n  <key>GOOGLE_APP_KEY</key>\n  <string>hunter222!</string>\n  <key>CFBundleIdentifier</key>\n  <string>com.example.app</string>\n  <key>DEBUG_MODE</key><true/>\n</dict>"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!')->not->toContain('GOOGLE_APP_KEY')->not->toContain('CFBundleIdentifier')->not->toContain('com.example.app')
        ->and(array_filter($patterns, fn (string $pattern): bool => str_contains($pattern, '<')))->toBe([], 'the lines are ordinary');
});

it('takes the next name in JSON for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ['{
  "token_uri": "https://oauth2.googleapis.com/token",
  "auth_provider_x509_cert_url": "https://www.example.com/certs",
  "grant": "token",
  "client_x509_cert_url": "x",
  "private_key": "short-key-1"
}'], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('short-key-1')->not->toContain('auth_provider_x509_cert_url')->not->toContain('client_x509_cert_url');
});

it('takes the user name of a Secret for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["kind: Secret\ndata:\n  login: " . base64_encode('alex-the-user') . "\n  password: " . base64_encode('hunter222!') . "\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!')->not->toContain('alex-the-user');
});

it('leaves out the ordinary lines of a .netrc', function (string $password) {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine api.heroku.com\n  login git-user\n  password {$password}\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain($password)->not->toContain('machine api.heroku.com')->not->toContain('login git-user');
})->with(['a UUID' => ['0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9'], 'a short one' => ['hunter22!']]);

it('leaves out the ordinary lines of a .netrc but takes a short password with the word before it', function () {
    $patterns = ($this->file)(SandboxSecrets::script([], ["# password for the deploy bot\nmachine api.heroku.com # a password of the old team\n  login git-user\n  password abc # password by mail\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns');

    expect($patterns)->toBe("password abc\n");
});

it('reads a comment of a .netrc only when it holds a login', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["# password authentication-method for the deploy bot\nmachine api.heroku.com login git-user password hunter222!\n# machine b.example.com login sam password second-pass-2\n# machine c.example.com\n#   login sam\n#   password third-pass-3\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!', 'second-pass-2', 'third-pass-3')->not->toContain('authentication-method')->not->toContain('password authentication-method');
});

it('recognises a token that a .netrc holds as the login', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine git.example.com login 0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9 password x\nmachine b.example.com login sam-the-very-second-user password x\nmachine c.example.com login build-agent-linux-01@example.com password x\nmachine d.example.com login v1.0a1b2c3d4e5f6a7b8c9d== password x\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9', 'v1.0a1b2c3d4e5f6a7b8c9d==')->not->toContain('sam-the-very-second-user')->not->toContain('build-agent-linux-01');
});

it('takes the next name in a list for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["DB_PASSWORD: short-key-1\nSENSITIVE = ['password', 'credit_card', 'api_key', 'security-code']\nif name in ('password', 'phone_number'):\n\$hidden = array('password', 'postal_code');\nconnect('password', 'correct-horse-battery')\ndefine ('DB_PASSWORD', 'other-horse-battery');\ndefine('DB_PASSWORD', 'my_secret_password');\n\$request->except('password', 'password_confirmation');\n\$request->only('password', 'remember_device');\n\$request->validate('password', 'new_password');\nrun(['--password', 'wrong-horse-battery'])\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('short-key-1', 'correct-horse-battery', 'wrong-horse-battery', 'other-horse-battery', 'my_secret_password')->not->toContain('password_confirmation')->not->toContain('remember_device')->not->toContain('new_password')->not->toContain('credit_card')->not->toContain('security-code')->not->toContain('phone_number')->not->toContain('postal_code');
});

it('takes the name before a value in XML for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["<entry>\n  <key>db_password</key>\n  <value>hunter222!</value>\n</entry>"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!')->not->toContain('db_password');
});

it('takes an ordinary address of a Secret for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["kind: Secret\ndata:\n  login-url: " . base64_encode('https://login.example.com/start') . "\n  login-link: " . base64_encode('https://login.example.com/t/0a1b2c3d4e5f6a7b8c9d') . "\n  login-tenant: " . base64_encode('https://login.example.com/0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9/oauth2/v2.0/token') . "\n  login-host: " . base64_encode('login.example.com:8443') . "\n  login-db: " . base64_encode('https://sam:second-pass-2@example.com') . "\n  password: " . base64_encode('hunter222!') . "\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222!', 'second-pass-2', 'https://login.example.com/t/0a1b2c3d4e5f6a7b8c9d')->not->toContain('https://login.example.com/0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9/oauth2/v2.0/token')->not->toContain('https://login.example.com/start')->not->toContain('login.example.com:8443');
});

it('tells a password from ordinary text in every place of a .netrc', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["# password authentication\n#machine a.example.com login sam password first-pass-1\n# login sam password correct-horse-battery\n# password third-pass-3 # old one\n# password verification-step, see below\nmachine d.example.com login sam password \"two words # fourth-pass-4\"\nmachine e.example.com\n  login sam # the old name\n  password wrong-horse-battery\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-pass-1', 'correct-horse-battery', 'third-pass-3', 'two words # fourth-pass-4', 'wrong-horse-battery')->not->toContain('authentication')->not->toContain('password authentication')->not->toContain('verification-step,')->not->toContain('password verification-step,');
});

it('reads the comments of a .netrc apart from its logins', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["# Set your login and password here\nmachine a.example.com\n  login sam # app password\n  password first-pass-1\n# machine b.example.com\n#   login sam\n#   password correct-horse-battery\n# ask for a login\n# password verification-step\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-pass-1', 'correct-horse-battery')->not->toContain('password here')->not->toContain('verification-step');
});

it('recognises a passphrase of words in every place of a .netrc', function (string $login) {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine a.example.com login sam password short-key-1\n{$login} password correct-horse-battery\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('correct-horse-battery');
})->with(['machine b.example.com', 'machine b.example.com login sam', 'machine b.example.com account team', 'default', 'machine b.example.com login sam port 993', 'machine b.example.com login sam protocol https', 'machine b.example.com login password']);

it('recognises a link that signs in with a UUID', function (string $link) {
    $value = "kind: Secret\ndata:\n  login-link: " . base64_encode($link) . "\n  password: " . base64_encode('hunter222!') . "\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain($link);
})->with(['https://example.com/0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9', 'https://example.com/magic/0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9', 'https://example.com/login?code=0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9', 'https://example.com/magic/0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9/confirm']);

it('recognises a password of a .netrc that starts with a #', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine a.example.com login sam password #hunter222!\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('#hunter222!');
});

it('reads a login that somebody switched off with words around it', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine a.example.com login sam password first-pass-1\n# old: machine b.example.com login sam password correct-horse-battery\n# login sam password wrong-horse-battery (old)\n# the login with password authentication-only\n# a machine account password policy-of-ours\n# login name, password required-by-mail\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('correct-horse-battery', 'wrong-horse-battery')->not->toContain('authentication-only')->not->toContain('password authentication-only')->not->toContain('password policy-of-ours')->not->toContain('password required-by-mail');
});

it('recognises an old password between an active login and its password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine a.example.com\n  login sam\n  # password correct-horse-battery\n  password first-pass-1\n# password authentication-method\nmachine b.example.com login sam password second-pass-2\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('correct-horse-battery', 'first-pass-1', 'second-pass-2')->not->toContain('authentication-method');
});

it('takes a short password of a switched-off login with the word before it', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["machine a.example.com login sam password first-pass-1\n# machine b.example.com login sam password  abc\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('password  abc');
});

it('recognises an old password anywhere before the new one of a login', function (string $between) {
    $value = "machine a.example.com\n{$between}\n  # password correct-horse-battery\n  password first-pass-1\n# password authentication-method\n";
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('correct-horse-battery', 'first-pass-1')->not->toContain('authentication-method');
})->with(['an empty line' => ["  login sam\n"], 'a port' => ["  login sam\n  port 993"], 'a comment' => ["  login sam\n  # changed in May"], 'a user named password' => ['  login password'], 'a default entry' => ["  login sam password second-pass-2\ndefault"], 'a second login' => ["  login sam password second-pass-2\n  login alex"], 'a password before its login' => ["  password second-pass-2\n  login sam"]]);

it('takes a heading below a complete login for ordinary text', function () {
    $value = "machine a.example.com password first-pass-1 login sam\n# password authentication-method\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain('first-pass-1')->not->toContain('authentication-method');
});

it('takes a sign behind the word password in a comment for no password', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["# login and password = the ones of the vault\n# password - see the vault\nmachine a.example.com login sam password first-pass-1\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-pass-1')->not->toContain('password =')->not->toContain('password -');
});

it('takes one ordinary word behind password in a comment for text', function () {
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["# the login needs password rotation\n# use the same login as password management\nmachine a.example.com\n  login sam\n  # password authentication\n  # password correct-horse-battery (old)\n  password first-pass-1\n# was: machine b.example.com login sam password correcthorsebattery\n# machine c.example.com\n#   login sam\n#   password wronghorsebattery\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-pass-1', 'correct-horse-battery', 'correcthorsebattery', 'wronghorsebattery')->not->toContain('password rotation')->not->toContain('password management')->not->toContain('authentication')->not->toContain('password authentication');
});

it('recognises a password of one word in a comment when it is no ordinary word', function () {
    $value = "machine a.example.com\n  login sam\n  # password CorrectHorseBattery\n  password first-pass-1\n# old: machine b.example.com login sam\n#   password wronghorsebattery\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain('CorrectHorseBattery', 'wronghorsebattery', 'first-pass-1');
});

it('takes a sentence about a login in a comment of a .netrc for text', function (string $sentence) {
    $value = "# {$sentence}\nmachine a.example.com login sam password first-pass-1\n";
    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('first-pass-1')
        ->and(array_filter($patterns, fn (string $pattern): bool => str_contains($pattern, 'authentication')))->toBe([]);
})->with([
    'login requires password authentication', 'account needs password authentication', 'default password authentication', 'the login needs password authentication',
    'use the same login as password authentication', 'the machine login needs password authentication', 'the machine user login requires password authentication', 'machine users login with password authentication',
    'machine a.example.com needs password authentication',
    'default login uses password authentication', 'default login is password authentication', "login details\n# password authentication", "login uses\n# password authentication", "machine names\n# password authentication",
    "machine b.example.com login sam password x\n# password authentication",
    "\nmachine b.example.com\n# login details\n# password authentication\nlogin alex password x", "\nmachine b.example.com login alex password x\n# login name\n# password authentication",
    "default\n# login uses password authentication", "machine names\n# login uses password authentication", "machine names\n# password authentication\n# login uses it",
]);

it('recognises a password of one word in a login that somebody switched off', function (string $login) {
    $value = "machine a.example.com login sam password first-pass-1\n{$login}\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain('correcthorsebattery');
})->with([
    '# machine gitlab login sam password correcthorsebattery', '# default login sam password correcthorsebattery', '# machine b.example.com:8443 login sam password correcthorsebattery',
    '# old: machine "b.example.com" login "sam" password correcthorsebattery', '# machine "b.example.com" password correcthorsebattery', '# old: machine localhost login sam password correcthorsebattery', '# old: machine b.example.com:8443 login sam password correcthorsebattery',
    "# machine gitlab\n#   login sam\n#   password correcthorsebattery", "# default\n#   login sam\n#   password correcthorsebattery",
    "# machine gitlab\n# port 993\n# login sam\n# password correcthorsebattery",
    "# machine gitlab\n# port 993\n# protocol imap\n# login sam\n# password correcthorsebattery",
    '# machine gitlab port 993 login sam password correcthorsebattery', "machine gitlab login alex password second-pass-2\n# login sam\n# password correcthorsebattery", "machine gitlab\n# password correcthorsebattery\n# login sam\nlogin alex password second-pass-2",
    '# machine gitlab login info password correcthorsebattery', "# machine gitlab\n# login data\n# password correcthorsebattery",
    "# machine gitserver login sam\n# password correcthorsebattery", "machine gitlab\n# login sam\n# password correcthorsebattery\nlogin alex password second-pass-2", "# machine gitlab\n# password correcthorsebattery\n# login sam", "# machine gitlab\r\n# password correcthorsebattery\r\n#\tlogin   sam\r", "# machine gitlab\n# protocol imap\n# login sam\n# password correcthorsebattery", "# machine gitlab\n# login svc-password\n# password correcthorsebattery", "# machine gitlab\n# login sam (password below)\n# password correcthorsebattery", '# machine gitserver password correcthorsebattery login sam',
]);

it('recognises a passphrase in every form of a switched-off login', function (string $login) {
    $value = "machine a.example.com login sam password first-pass-1\n{$login}\n";

    expect(explode("\n", ($this->file)(SandboxSecrets::script([], [$value], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns')))->toContain('correct-horse-battery');
})->with(["# machine gitserver\n# login sam\n# password correct-horse-battery", "# default\n# login sam\n# password correct-horse-battery", '# default password correct-horse-battery', "# login sam\n# password correct-horse-battery"]);

it('recognises the login in a Docker config inside a Secret', function () {
    $config = base64_encode('{"auths":{"ghcr.io":{"auth":"' . base64_encode('sam:hunter222') . '"}}}');
    $account = base64_encode('{"type":"service_account","private_key":"short-key-1"}');

    $patterns = explode("\n", ($this->file)(SandboxSecrets::script([], ["kind: Secret\ndata:\n  .dockerconfigjson: {$config}\n  account.json: {$account}\n"], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns)->toContain('hunter222', 'short-key-1');
});

it('reads the largest key that holds base64 in base64 without trouble', function () {
    $value = 'APP_PASSWORD=hunter22!';

    while (strlen($next = 'password: "' . base64_encode("{$value}\n") . '"') < SecretValue::MAX_LENGTH) {
        $value = $next;
    }

    $file = base64_encode(str_repeat("line of a file\n", 780) . 'APP_PASSWORD=second-pass-2');
    $started = hrtime(true);
    $patterns = fn (string $key): array => explode("\n", ($this->file)(SandboxSecrets::script([], [$key], 'yak-thread-1', null, 'http://10.100.0.1:8787'), 'patterns'));

    expect($patterns($value))->not->toBeEmpty()
        ->and($patterns($file))->toContain('second-pass-2')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5);
});

it('knows by its name whether a variable can hold a secret', function (bool $isSecret, array $variables) {
    expect(array_filter($variables, fn (string $variable): bool => SecretValue::isSecretName($variable) !== $isSecret))->toBe([]);
})->with([
    'no secret' => [false, ['AWS_ACCESS_KEY_ID', 'CLOUDFLARE_ACCOUNT_ID', 'AWS_BUCKET', 'AWS_PROFILE', 'AWS_DEFAULT_REGION', 'MAIL_FROM_ADDRESS', 'MYSQL_HOST', 'MYSQL_USER', 'DB_DATABASE', 'SERVICE_ACCOUNT_EMAIL', 'AWS_ROLE_SESSION_NAME', 'PASSPORT_CLIENT_ID', 'PRIVATE_SUBNET_ID']],
    'a secret' => [true, ['VAULT_SECRET_ID', 'FIREBASE_SERVICE_ACCOUNT', 'AWS_SESSION_TOKEN', 'SESSION_ID', 'DB_PASS', 'DBPASSWORD_ID', 'VAULT_SECRET2_ID', 'APP_SECRETKEY_ID', 'USER_SESSION', 'PRIVATE_KEY', 'APP_CREDENTIALS_ID', 'DATABASE_URL', 'SENTRY_DSN', 'STRIPE_KEY', 'MYSQL_PWD', 'SOMETHING']],
]);

it('finds the login in an address', function (string $value, array $secrets, bool $hasLogin = true) {
    expect(SecretValue::secretsInAddresses($value))->toBe($secrets)
        ->and(SecretValue::hasLogin($value))->toBe($hasLogin);
})->with([
    'a password' => ['mysql://app:hunter2horse@db', ['hunter2horse']],
    'without a user' => ['redis://:hunter2horse@cache', ['hunter2horse']],
    'two on one line' => ['amqp://a:first-pass-1@mq,redis://:second-pass-2@cache', ['first-pass-1@mq,redis://:second-pass-2', 'second-pass-2', 'first-pass-1']],
    'an @ in the password' => ['amqp://a:first-p@ss-1@mq', ['first-p@ss-1', 'first-p']],
    'an @ at the start of the password' => ['mysql://app:@Secret123@db', ['@Secret123']],
    'an @ in the user' => ['smtp://sam@example.com:hunter2horse@mail', ['hunter2horse']],
    'digits and a sign' => ['mysql://app:2024#Secret@db', ['2024#Secret']],
    'digits and a slash' => ['mysql://app:2024/Secret@db', ['2024/Secret']],
    'a token as the user' => ['https://tok_0123456789abcdef@git.example.com/a.git', ['tok_0123456789abcdef']],
    'a token as the user, with a word' => ['https://tok_0123456789abcdef:x-oauth-basic@git.example.com', ['x-oauth-basic', 'tok_0123456789abcdef']],
    'a user' => ['ssh://deploy@example.com', []],
    'a port and a path' => ['https://example.com:8443/users/@me', []],
    'no login' => ['https://api-server-01.example.com:8443/users', [], false],
]);

it('finds a password behind an address with a port', function (string $value) {
    expect(SecretValue::secretsInAddresses($value))->toContain('second-pass-2');
})->with([
    'in JSON' => ['{"api":"https://api.example.com:8443","db":"mysql://app:second-pass-2@db"}'],
    'in a list' => ['http://one.example.com:9200,http://app:second-pass-2@two.example.com:9200'],
    'in a query' => ['https://example.com:8443?next=https://app:second-pass-2@example.com'],
    'behind a user without a password' => ['amqp://guest@mq:5672,redis://:second-pass-2@cache'],
]);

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
    $card->forceFill(['approval' => ['source' => 'paste', 'hosts' => $card->hosts, 'audience' => 'person', 'also' => [], 'value' => 'real-key-123456']])->save();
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

it('checks the commits that a push of Claude names, whatever is checked out and wherever the repository keeps its hooks', function (?string $hooksPath) {
    $root = sys_get_temp_dir() . '/yak-hook-' . uniqid();
    $script = SandboxSecrets::script([], ['real-key-123456'], 'yak-thread-1', null, 'http://10.100.0.1:8787');
    preg_match("#printf %s '([^']*)' \| base64 -d > /run/yak-secrets/hooks/\.new#", $script, $hook);
    preg_match("#printf %s '([^']*)' \| base64 -d > /run/yak-secrets/bin/\.new#", $script, $git);
    $here = fn (string $text): string => str_replace('/run/yak-secrets', $root, $text);
    $yak = fn (string ...$arguments) => Process::path("{$root}/work")->run(['git', '-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', ...$arguments]);
    // A command of Claude first reads the variables, as bash-setup.sh does.
    $claude = fn (string $command) => Process::path("{$root}/work")->run(['bash', '-c', ". {$root}/env; {$command}"]);

    try {
        File::makeDirectory("{$root}/work", recursive: true);
        File::makeDirectory("{$root}/hooks");
        Process::run(['git', 'init', '-q', '--bare', "{$root}/remote.git"])->throw();
        $yak('init', '-q', '-b', 'main')->throw();
        $yak('remote', 'add', 'origin', "{$root}/remote.git")->throw();
        $yak('config', 'user.name', 'Claude')->throw();
        $yak('config', 'user.email', 'claude@example.com')->throw();
        $yak('commit', '-q', '--allow-empty', '-m', 'clean')->throw();
        $yak('switch', '-q', '-c', 'feature')->throw();
        file_put_contents("{$root}/work/notes.txt", 'key: real-key-123456');
        $yak('add', 'notes.txt')->throw();
        $yak('commit', '-q', '-m', 'notes')->throw();

        foreach (['env', 'patterns', 'check-commits'] as $file) {
            file_put_contents("{$root}/{$file}", $here(($this->file)($script, $file)));
        }

        file_put_contents("{$root}/hooks/pre-push", $here((string) base64_decode($hook[1] ?? '')));
        chmod("{$root}/hooks/pre-push", 0755);
        preg_match('/^for name in .+ done$/m', $script, $links);
        Process::run(['sh', '-c', $here($links[0] ?? 'false')])->throw();
        File::makeDirectory("{$root}/bin");
        file_put_contents("{$root}/bin/git", $here((string) base64_decode($git[1] ?? '')));
        chmod("{$root}/bin/git", 0755);

        // The repository's own hooks still run, also from another folder, as Husky sets it up.
        $own = "{$root}/work/" . ($hooksPath ?? '.git/hooks');
        File::ensureDirectoryExists($own);
        file_put_contents("{$own}/pre-push", "#!/bin/sh\ncat >> {$root}/pushed\n");
        // A push from inside a hook is checked as well.
        file_put_contents("{$own}/commit-msg", "#!/bin/sh\ngrep -q refused \"\$1\" && exit 1\ngrep -q nested \"\$1\" && { git push origin feature || exit 1; }\nexit 0\n");
        $others = ['pre-commit', 'prepare-commit-msg', 'post-commit', 'post-checkout', 'pre-rebase', 'post-rewrite', 'pre-merge-commit', 'post-merge', 'pre-applypatch', 'applypatch-msg', 'post-applypatch', 'pre-auto-gc'];
        array_map(fn (string $name): int|false => file_put_contents("{$own}/{$name}", "#!/bin/sh\necho {$name} >> {$root}/ran\n"), $others);
        array_map(fn (string $name): bool => chmod("{$own}/{$name}", 0755), ['pre-push', 'commit-msg', ...$others]);
        $hooksPath === null || $yak('config', 'core.hooksPath', $hooksPath)->throw();

        // As Yak's own pushes run it: for HEAD, or for a branch that they name.
        $check = fn (string ...$commits): ?int => $yak('-c', "alias.yak-check-commits=!bash {$root}/check-commits", 'yak-check-commits', ...$commits)->exitCode();
        expect($check())->toBe(SandboxSecrets::KEY_IN_COMMIT)->and($check('main'))->toBe(0)->and($check('missing'))->not->toBe(0);

        // Lefthook, pre-commit and Git LFS ask for the folder to write their hooks in, and need the one of the repository.
        expect(trim($claude('command -v git')->output()))->toBe("{$root}/bin/git")
            ->and(trim($claude('git -C . rev-parse --git-path hooks')->output()))->toBe($hooksPath ?? '.git/hooks')
            ->and(trim($claude('git config core.hooksPath')->output()))->toBe((string) $hooksPath)
            ->and(trim($claude('git -c user.name=x var GIT_AUTHOR_IDENT')->output()))->toStartWith('x <')
            ->and($claude('git -c')->successful())->toBeFalse();

        expect($claude('git push origin main')->successful())->toBeTrue('the key is only on the branch that is checked out')
            ->and(file_get_contents("{$root}/pushed"))->toContain('refs/heads/main')
            ->and($claude('git push origin feature')->errorOutput())->toContain('A commit holds a key');

        $pushed = file_get_contents("{$root}/pushed");
        expect($claude('git push origin main')->successful())->toBeTrue()
            ->and(file_get_contents("{$root}/pushed"))->toBe($pushed, 'Git sends no line when there is nothing to push');

        $yak('switch', '-q', 'main')->throw();
        expect($check())->toBe(0)->and($check('feature'))->toBe(SandboxSecrets::KEY_IN_COMMIT)
            ->and($claude('git push origin feature')->successful())->toBeFalse()
            ->and($claude('git push origin main:copy feature')->successful())->toBeFalse()
            ->and($claude('git push --no-verify origin feature')->errorOutput())->toContain('A commit holds a key')
            ->and($claude('git push origin feature --no-verif')->errorOutput())->toContain('A commit holds a key')
            ->and($claude('git push --no-verify origin main:unverified')->successful())->toBeTrue()
            ->and(file_get_contents("{$root}/pushed"))->not->toContain('unverified')
            ->and($claude('git push origin main:copy')->successful())->toBeTrue()
            ->and($claude('git push origin --delete copy')->successful())->toBeTrue()
            ->and($claude('git commit --allow-empty -m refused')->successful())->toBeFalse()
            ->and($claude('git commit --allow-empty -m nested')->errorOutput())->toContain('A commit holds a key')
            ->and($claude('git commit --allow-empty -m fine')->successful())->toBeTrue()
            ->and($claude('for name in ' . implode(' ', $others) . '; do git hook run "$name" || exit 1; done')->successful())->toBeTrue()
            ->and(array_values(array_diff($others, explode("\n", (string) file_get_contents("{$root}/ran")))))->toBe([])
            ->and($yak('ls-remote', '--heads', 'origin')->output())->toContain('refs/heads/main')->not->toContain('feature');
    } finally {
        File::deleteDirectory($root);
    }
})->with(['its own folder' => [null], 'a folder of the repository' => ['.husky/_']]);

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
