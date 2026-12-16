<?php

use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\ApiRequestNotSent;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Thread;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\FakeSandboxManager;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Process\ProcessResult as ProcessResultContract;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process;

/** Runs every sandbox command on this machine, records the command lines, and lets a test act while one runs. */
class LocalCurlSandbox extends FakeSandboxManager
{
    /** @var list<string> */
    public array $commands = [];

    public ?Closure $whileRunning = null;

    public ?string $failOperation = null;

    /** @var array<string, int|null> the host timeout of the last command of each operation */
    public array $timeouts = [];

    public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResultContract
    {
        $this->commands[] = implode(' ', $command);
        $this->timeouts[substr((string) ($command[3] ?? ''), strlen('yak-api-'))] = $timeout;

        if ($this->failOperation !== null && ($command[3] ?? '') === "yak-api-{$this->failOperation}") {
            throw SandboxCommandFailed::for('test', ProcessFacade::result(exitCode: 1));
        }

        $process = new Process($command);
        $process->setInput($stdin);
        $process->setTimeout($timeout);
        $process->start();

        try {
            while ($process->isRunning()) {
                $process->checkTimeout();
                ($this->whileRunning)?->__invoke($command);
                usleep(20000);
            }
        } catch (SymfonyTimeout $exception) {
            throw new ProcessTimedOutException($exception, new ProcessResult($process));
        }

        return new ProcessResult($process);
    }
}

beforeEach(function (): void {
    $this->processes = [];
    $this->directory = sys_get_temp_dir() . '/yak-api-test-' . bin2hex(random_bytes(4));
    mkdir($this->directory);
    $this->visits = "{$this->directory}/visits";
    $this->thread = Thread::factory()->make();
    $this->sandbox = new LocalCurlSandbox;
    $this->callRoot = "{$this->directory}/calls";
    $this->curl = new SandboxCurl($this->sandbox, $this->callRoot);

    $this->start = function (array $command, array $environment = []): int {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $process = proc_open(
            array_map(fn (string $part): string => str_replace('{port}', (string) $port, $part), $command),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            base_path('tests/Fixtures/api'),
            [...getenv(), ...$environment, 'YAK_API_VISITS' => $this->visits],
        );
        $this->processes[] = $process;

        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (($connection = @fsockopen('127.0.0.1', $port)) !== false) {
                fclose($connection);

                return $port;
            }
            usleep(50000);
        }

        throw new RuntimeException('The test server did not start.');
    };
    $this->server = fn (): int => ($this->start)(['php', '-S', '127.0.0.1:{port}', 'server.php']);

    $this->send = function (int $port, string $path = '/echo', string $method = 'GET', string $body = '', array $headers = [], ?ApiTestKeyConfig $keyConfig = null, ?string $key = null, array $secrets = [], int $seconds = 10, ?string $callId = null, ?string $host = null, ?SandboxCurl $curl = null) {
        $input = ApiRequestInput::fromArray([
            'method' => $method,
            'path' => $path,
            'body' => $body,
            'headers' => array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => $value, 'isOn' => true], array_keys($headers), $headers),
        ]);

        return ($curl ?? $this->curl)->send($this->thread, $callId ?? 'call-' . bin2hex(random_bytes(3)), $port, $input, $keyConfig, $key, $secrets, $seconds, $host);
    };
    $this->echoed = fn ($result): array => json_decode($result->body, true);
    $this->keyHeader = new ApiTestKeyConfig('Key', 'make', 'header', 'X-Api-Key');
});

afterEach(function (): void {
    foreach ($this->processes as $process) {
        $status = proc_get_status($process);

        if ($status['running']) {
            proc_terminate($process, SIGKILL);
        }

        proc_close($process);
    }

    exec('rm -rf ' . escapeshellarg($this->directory));
});

it('sends parameters and a body with quotes, backslashes, line breaks and unicode byte for byte', function (): void {
    $port = ($this->server)();
    $body = json_encode(['q' => "say \"hi\" \\ back\nnew line\r\n", 'u' => 'Zoë €'], JSON_UNESCAPED_UNICODE);

    $get = ($this->send)($port, '/echo?a=1&b=two%20words');
    $post = ($this->send)($port, '/echo', 'POST', $body, ['Content-Type' => 'application/json']);

    expect($get->status)->toBe(200)->and(($this->echoed)($get)['query'])->toBe('a=1&b=two%20words')
        ->and($post->error)->toBeNull()
        ->and(($this->echoed)($post)['method'])->toBe('POST')
        ->and(base64_decode(($this->echoed)($post)['body']))->toBe($body)
        ->and(($this->echoed)($post)['headers']['CONTENT_TYPE'])->toBe('application/json')
        ->and($post->contentType)->toBe('application/json');
});

it('sends a header value with quotes, backslashes and a tab, and an empty header', function (): void {
    $port = ($this->server)();
    $value = "a \"quoted\" \\n \\d value\twith tab \\";

    $result = ($this->send)($port, '/echo', 'GET', '', ['X-Odd' => $value, 'X-Empty' => '']);
    $headers = ($this->echoed)($result)['headers'];

    expect($headers['HTTP_X_ODD'])->toBe($value)
        ->and($headers)->toHaveKey('HTTP_X_EMPTY')
        ->and($headers['HTTP_X_EMPTY'])->toBe('');
});

it('adds no Expect and no form content type of its own, and keeps the ones a person sets', function (): void {
    $port = ($this->server)();
    $body = str_repeat('z', 4000);

    $plain = ($this->echoed)(($this->send)($port, '/echo', 'POST', $body))['headers'];
    $set = ($this->echoed)(($this->send)($port, '/echo', 'POST', $body, ['Content-Type' => 'text/x-test', 'Expect' => '100-continue']))['headers'];

    expect($plain)->not->toHaveKey('CONTENT_TYPE')->not->toHaveKey('HTTP_EXPECT')
        ->and($set['CONTENT_TYPE'])->toBe('text/x-test')
        ->and($set['HTTP_EXPECT'])->toBe('100-continue');
});

it('sends the Host header it is given while the address stays 127.0.0.1', function (): void {
    $port = ($this->server)();

    $headers = ($this->echoed)(($this->send)($port, '/echo', host: 'app.preview.test'))['headers'];

    expect($headers['HTTP_HOST'])->toBe('app.preview.test');
});

it('returns a redirect as it is and does not follow it', function (): void {
    $port = ($this->server)();

    $result = ($this->send)($port, '/redirect');

    expect($result->status)->toBe(302)
        ->and(collect($result->headers)->firstWhere('name', 'Location')['value'])->toBe('/visited')
        ->and(file_get_contents($this->visits))->not->toContain('/visited');
});

it('cuts a 2 MB text answer at 1 MB on a character boundary', function (): void {
    $port = ($this->server)();

    $result = ($this->send)($port, '/big');

    expect($result->isBodyCut)->toBeTrue()
        ->and($result->bodyBytes)->toBe(2097152)
        ->and(strlen($result->body))->toBeBetween(1048573, 1048576)
        ->and(mb_check_encoding($result->body, 'UTF-8'))->toBeTrue();
});

it('gives only the type and size of an answer that is not text', function (): void {
    $port = ($this->server)();

    $result = ($this->send)($port, '/png');

    expect($result->body)->toBeNull()
        ->and($result->contentType)->toBe('image/png')
        ->and($result->bodyBytes)->toBe(filesize(base_path('tests/Fixtures/1x1.png')));
});

it('treats a compressed answer as not text and an empty answer as empty text', function (): void {
    $port = ($this->server)();

    $gzip = ($this->send)($port, '/gzip');
    $empty = ($this->send)($port, '/nocontent');

    expect($gzip->body)->toBeNull()->and($gzip->bodyBytes)->toBeGreaterThan(0)
        ->and($empty->status)->toBe(204)->and($empty->body)->toBe('')->and($empty->error)->toBeNull();
});

it('gives timeout for a route that hangs and unreachable for a closed port', function (): void {
    $port = ($this->server)();
    $closed = (function (): int {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    })();

    $startedAt = microtime(true);
    $hang = ($this->send)($port, '/hang', seconds: 1);
    $took = microtime(true) - $startedAt;

    expect($hang->error)->toBe('timeout')->and($took)->toBeLessThan(4)
        ->and(($this->send)($closed)->error)->toBe('unreachable');
});

it('gives incomplete, not unreachable, when the app took a POST and closed without answering', function (): void {
    $result = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'nothing']), '/echo', 'POST', '{"a":1}');

    expect($result->status)->toBeNull()->and($result->error)->toBe('incomplete');
});

it('places the key in the query, a header or a bearer token without it being an argument', function (): void {
    $port = ($this->server)();
    $key = 'tk_' . bin2hex(random_bytes(12));

    $query = ($this->echoed)(($this->send)($port, '/echo', keyConfig: new ApiTestKeyConfig('K', 'c', 'query', 'api_key'), key: $key));
    $header = ($this->echoed)(($this->send)($port, '/echo', keyConfig: $this->keyHeader, key: $key));
    $bearer = ($this->echoed)(($this->send)($port, '/echo', keyConfig: new ApiTestKeyConfig('K', 'c', 'bearer', null), key: $key));

    expect(file_get_contents($this->visits))->toContain("/echo?api_key={$key}")
        ->and($query['query'])->toBe('api_key=[redacted]')
        ->and($header['headers']['HTTP_X_API_KEY'])->toBe('[redacted]')
        ->and($bearer['headers']['HTTP_AUTHORIZATION'])->toBe('Bearer [redacted]')
        ->and($this->sandbox->commands)->not->toBeEmpty();

    foreach ($this->sandbox->commands as $command) {
        expect($command)->not->toContain($key);
    }
});

it('sends a basic key as HTTP Basic auth and hides it, its user and its password in the answer', function (): void {
    $port = ($this->server)();
    $user = 'user_' . bin2hex(random_bytes(6));
    $password = 'pass_' . bin2hex(random_bytes(6));
    $key = "{$user}:{$password}";

    $result = ($this->send)($port, '/echo', keyConfig: new ApiTestKeyConfig('K', 'c', 'basic', null), key: $key);
    $echoed = ($this->echoed)($result);
    $everything = $result->body . json_encode($result->headers);

    expect(file_get_contents($this->visits))->toContain('/echo')
        ->and($echoed['headers']['HTTP_AUTHORIZATION'])->toBe('Basic [redacted]')
        ->and($everything)->not->toContain($user)->not->toContain($password)->not->toContain(base64_encode($key));

    foreach ($this->sandbox->commands as $command) {
        expect($command)->not->toContain($key)->not->toContain(base64_encode($key));
    }
});

it('refuses a basic key whose password is too short to hide', function (): void {
    $port = ($this->server)();

    expect(fn () => ($this->send)($port, '/echo', keyConfig: new ApiTestKeyConfig('K', 'c', 'basic', null), key: 'long_user_name:abc'))
        ->toThrow(InvalidArgumentException::class, 'shorter than 4 characters');
});

it('removes the key in every form the app repeats it in', function (): void {
    $port = ($this->server)();
    $key = 'ab/cd+<&\'"\\' . bin2hex(random_bytes(10));

    $result = ($this->send)($port, '/leak', keyConfig: $this->keyHeader, key: $key);
    $everything = $result->body . json_encode($result->headers);

    expect($result->error)->toBeNull();

    foreach (SecretRedactor::forms($key) as $form) {
        expect($everything)->not->toContain($form);
    }

    expect($everything)->not->toContain(substr($key, 0, 8))->and($result->body)->toContain('[redacted]');
});

it('removes a key that straddles the cut and a key that straddles the end of what was read', function (int $offsetFromEnd): void {
    $port = ($this->server)();
    $key = 'Kq' . bin2hex(random_bytes(20)) . '/+%';
    $margin = max(array_map('strlen', SecretRedactor::forms($key)));
    $edge = SandboxCurl::BODY_BYTES + $margin;

    foreach ([[SandboxCurl::BODY_BYTES - 5, 0], [SandboxCurl::BODY_BYTES - 25, 0], [$edge - $offsetFromEnd, 0], [$edge - $offsetFromEnd, 3000]] as [$at, $repeated]) {
        $result = ($this->send)($port, "/straddle?at={$at}&rep={$repeated}", keyConfig: $this->keyHeader, key: $key);

        expect($result->error)->toBeNull()->and($result->isBodyCut)->toBeTrue()
            ->and($result->body)->not->toContain('Kq')
            ->and(mb_check_encoding($result->body, 'UTF-8'))->toBeTrue()
            ->and(strlen($result->body))->toBeLessThanOrEqual(SandboxCurl::BODY_BYTES);
    }
})->with([3, 8, 20]);

it('replaces Set-Cookie values and keeps repeated header names in order', function (): void {
    $port = ($this->server)();

    $result = ($this->send)($port, '/cookie');
    $cookies = array_values(array_filter($result->headers, fn (array $header): bool => strcasecmp($header['name'], 'Set-Cookie') === 0));

    expect($cookies)->toHaveCount(2)
        ->and(array_unique(array_column($cookies, 'value')))->toBe(['[redacted]'])
        ->and(array_column(array_filter($result->headers, fn (array $header): bool => $header['name'] === 'X-Dup'), 'value'))->toBe(['1', '2']);
});

it('counts the last header block and handles answers that end early or are not HTTP', function (): void {
    $interim = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'interim']));
    $early = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'early']));
    $garbage = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'garbage']));
    $nothing = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'nothing']));

    expect($interim->status)->toBe(200)->and($interim->body)->toBe('ok')
        ->and(array_column($interim->headers, 'value', 'name'))->toHaveKey('X-A')
        ->and(array_column($interim->headers, 'name'))->toBe(['X-A', 'X-A', 'Content-Length', 'Connection'])
        ->and($early->status)->toBe(200)->and($early->body)->toBe('abc')->and($early->error)->toBe('incomplete')
        ->and($garbage->status)->toBeNull()->and($garbage->error)->toBe('incomplete')
        ->and($nothing->error)->toBe('incomplete');
});

it('gives too_large when the app sends more than the download limit, with or without a length', function (string $path): void {
    $port = ($this->server)();
    $curl = new SandboxCurl($this->sandbox, $this->callRoot, 1048576);

    $result = ($this->send)($port, $path, curl: $curl);

    expect($result->error)->toBe('too_large');
})->with(['/big', '/stream']);

it('refuses a URL over 64 KB with the key in it without sending', function (): void {
    $port = ($this->server)();
    $input = ApiRequestInput::fromArray([
        'method' => 'GET',
        'path' => '/echo',
        'parameters' => array_map(fn (int $index): array => ['name' => "p{$index}", 'value' => str_repeat('a', 8000), 'isOn' => true], range(1, 8)),
    ]);

    $result = $this->curl->send($this->thread, 'long-url', $port, $input, new ApiTestKeyConfig('K', 'c', 'query', 'k'), str_repeat('~', 4000), [], 10);

    expect($result->error)->toBe('url_too_large')->and($this->sandbox->commands)->toBeEmpty();
});

it('removes the call directory after success, a timeout and an exception', function (): void {
    $port = ($this->server)();

    ($this->send)($port, '/echo', 'POST', 'body', callId: 'ok-call');
    ($this->send)($port, '/hang', seconds: 1, callId: 'timeout-call');
    $this->sandbox->failOperation = 'read';

    expect(fn () => ($this->send)($port, '/echo', 'POST', 'body', callId: 'error-call'))->toThrow(SandboxCommandFailed::class)
        ->and(glob("{$this->callRoot}/*"))->toBe([]);
});

it('stops curl when the exec itself times out', function (): void {
    $port = ($this->server)();
    $sandbox = new class extends LocalCurlSandbox
    {
        public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResultContract
        {
            return parent::exec($thread, $command, $stdin, $env, ($command[3] ?? '') === 'yak-api-send' ? 1 : $timeout);
        }
    };

    $result = ($this->send)($port, '/hang', seconds: 30, callId: 'exec-timeout', curl: new SandboxCurl($sandbox, $this->callRoot));

    expect($result->error)->toBe('timeout')->and(glob("{$this->callRoot}/*"))->toBe([]);
    $pgrep = new Process(['pgrep', '-f', "{$this->callRoot}/exec-timeout"]);
    $pgrep->run();
    expect($pgrep->getOutput())->toBe('');
});

it('cancels a running call within 2 seconds', function (): void {
    $port = ($this->server)();
    $canceledAt = null;
    $this->sandbox->whileRunning = function (array $command) use (&$canceledAt): void {
        if (($command[3] ?? '') === 'yak-api-send' && $canceledAt === null && file_exists("{$this->callRoot}/cancel-call/pid")) {
            usleep(300000);
            $canceledAt = microtime(true);
            $this->curl->cancel($this->thread, 'cancel-call');
        }
    };

    $result = ($this->send)($port, '/hang', seconds: 30, callId: 'cancel-call');

    expect($result->error)->toBe('canceled')->and(microtime(true) - $canceledAt)->toBeLessThan(2);
});

it('honours a cancel that came before the call directory existed', function (): void {
    $port = ($this->server)();
    $this->curl->cancel($this->thread, 'early-call');

    expect(is_dir("{$this->callRoot}/early-call"))->toBeTrue()
        ->and(substr(sprintf('%o', fileperms("{$this->callRoot}/early-call")), -3))->toBe('700');

    $result = ($this->send)($port, '/echo', method: 'POST', body: 'x', callId: 'early-call');

    expect($result->error)->toBe('canceled')
        ->and(file_exists($this->visits))->toBeFalse()
        ->and(file_exists("{$this->callRoot}/early-call"))->toBeFalse();
});

it('does nothing when a call it does not know is cleaned', function (): void {
    $this->sandbox->exec($this->thread, ['bash', '-c', 'x', 'yak-api-stop', $this->callRoot, 'unknown', 'clean']);

    expect(file_exists("{$this->callRoot}/unknown"))->toBeFalse();
});

it('refuses a call id that is not letters, digits and hyphens', function (string $callId): void {
    $port = ($this->server)();

    expect(fn () => ($this->send)($port, callId: $callId))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->curl->cancel($this->thread, $callId))->toThrow(InvalidArgumentException::class);
})->with(['../x', 'a/b', '', str_repeat('a', 65), "a\n"]);

it('hides what it cannot read and refuses what cannot be hidden', function (): void {
    $port = ($this->server)();

    expect(fn () => ($this->send)($port, keyConfig: $this->keyHeader, key: 'abc'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->send)($port, keyConfig: $this->keyHeader, key: 'abcdé'))->toThrow(InvalidArgumentException::class, 'A test key can only hold printable ASCII without spaces.')
        ->and(fn () => ($this->send)($port, keyConfig: $this->keyHeader, key: 'abc def'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->send)($port, secrets: ['xy']))->toThrow(InvalidArgumentException::class)
        ->and(($this->send)($port, secrets: [''])->status)->toBe(200)
        ->and($this->sandbox->commands)->toHaveCount(3);
});

it('fails the call when the body cannot be put in place or the answer cannot be read', function (string $operation): void {
    $port = ($this->server)();
    $this->sandbox->failOperation = $operation;

    expect(fn () => ($this->send)($port, '/echo', 'POST', 'body'))->toThrow(SandboxCommandFailed::class)
        ->and(glob("{$this->callRoot}/*"))->toBe([]);
})->with(['prepare', 'read']);

it('ends as not sent, not as a timeout, when the body step times out', function (): void {
    $port = ($this->server)();
    $sandbox = new class extends LocalCurlSandbox
    {
        public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResultContract
        {
            if (($command[3] ?? '') === 'yak-api-prepare') {
                throw new ProcessTimedOutException(Mockery::mock(SymfonyTimeout::class), ProcessFacade::result());
            }

            return parent::exec($thread, $command, $stdin, $env, $timeout);
        }
    };
    $curl = new SandboxCurl($sandbox, $this->callRoot);

    expect(fn () => ($this->send)($port, '/echo', 'POST', 'body', curl: $curl))->toThrow(ApiRequestNotSent::class)
        ->and(file_exists($this->visits))->toBeFalse();
});

it('fails the call when the read answer has no sections', function (): void {
    $port = ($this->server)();
    $sandbox = new class extends LocalCurlSandbox
    {
        public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResultContract
        {
            return ($command[3] ?? '') === 'yak-api-read' ? ProcessFacade::result('nonsense') : parent::exec($thread, $command, $stdin, $env, $timeout);
        }
    };

    expect(fn () => ($this->send)($port, curl: new SandboxCurl($sandbox, $this->callRoot)))->toThrow(SandboxCommandFailed::class);
});

it('drops a folded Set-Cookie line and trims a header name', function (): void {
    $result = ($this->send)(($this->start)(['php', 'raw.php', '{port}', 'folded']));

    expect(array_column($result->headers, 'name'))->toBe(['Set-Cookie', 'X-B', 'Content-Length'])
        ->and(json_encode($result->headers))->not->toContain('hidden');
});

it('removes call directories older than an hour when it starts', function (): void {
    $port = ($this->server)();
    mkdir("{$this->callRoot}/stale", 0700, true);
    mkdir("{$this->callRoot}/fresh", 0700, true);
    touch("{$this->callRoot}/stale", time() - 7200);

    ($this->send)($port);

    expect(file_exists("{$this->callRoot}/stale"))->toBeFalse()->and(file_exists("{$this->callRoot}/fresh"))->toBeTrue();
});

it('marks every parameter that can hold the key or an unredacted answer as sensitive', function (): void {
    $names = ['url', 'key', 'secrets', 'forms', 'output', 'raw', 'bytes', 'text', 'result', 'stdin', 'value', 'keyParameter'];
    $classes = [SandboxCurl::class];

    foreach ($classes as $class) {
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if (in_array($parameter->getName(), $names, true)) {
                    expect($parameter->getAttributes(SensitiveParameter::class))->not->toBeEmpty("{$class}::{$method->getName()}({$parameter->getName()})");
                }
            }
        }
    }

    expect((new ReflectionMethod(ApiRequestInput::class, 'url'))->getParameters()[1]->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
});

it('keeps the host timeouts of the calls around curl inside the 40 second reserve of the job', function (): void {
    $port = ($this->server)();

    ($this->send)($port, '/echo', 'POST', 'body', seconds: 10);
    $this->curl->cancel($this->thread, 'call-cancel');

    $timeouts = $this->sandbox->timeouts;

    expect($timeouts['prepare'])->toBe(SandboxCurl::PREPARE_SECONDS)
        ->and($timeouts['read'])->toBe(SandboxCurl::READ_SECONDS)
        ->and($timeouts['stop'])->toBe(SandboxCurl::STOP_SECONDS)
        ->and(SandboxCurl::GRACE_SECONDS + SandboxCurl::PREPARE_SECONDS + SandboxCurl::READ_SECONDS + SandboxCurl::STOP_SECONDS)->toBe(SendApiRequestJob::RESERVE_SECONDS);
});

it('stops a call with the seconds it is given', function (): void {
    $this->curl->cancel($this->thread, 'call-short', 5);

    expect($this->sandbox->timeouts['stop'])->toBe(5);
});
