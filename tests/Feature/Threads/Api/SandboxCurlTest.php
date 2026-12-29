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
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process;

/**
 * Runs every sandbox command on this machine and records the command lines. A test can fail a step, answer
 * a step itself, shorten curl's limit or the host's limit, and act while curl runs.
 */
class LocalCurlSandbox extends FakeSandboxManager
{
    /** @var list<string> */
    public array $commands = [];

    /** @var array<string, int|null> the host timeout of the last command of each operation */
    public array $timeouts = [];

    /** @var array<string, Closure(): ProcessResultContract> what happens in place of running an operation */
    public array $instead = [];

    public ?float $sendHostSeconds = null;

    public ?string $curlSeconds = null;

    public ?string $config = null;

    public ?Closure $whileSending = null;

    public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResultContract
    {
        $operation = substr((string) ($command[3] ?? ''), strlen('yak-api-'));
        $this->commands[] = implode(' ', $command);
        $this->timeouts[$operation] = $timeout;

        if (isset($this->instead[$operation])) {
            return ($this->instead[$operation])();
        }

        if ($operation === 'send') {
            $this->config = $stdin;

            if ($this->curlSeconds !== null) {
                $stdin = str_replace("max-time = 1\n", "max-time = {$this->curlSeconds}\n", (string) $stdin);
            }
        }

        $process = new Process($command);
        $process->setInput($stdin);
        $process->setTimeout($operation === 'send' ? ($this->sendHostSeconds ?? $timeout) : $timeout);

        try {
            $process->start();

            while ($operation === 'send' && $this->whileSending !== null && $process->isRunning()) {
                ($this->whileSending)();
            }

            $process->wait();
        } catch (ProcessSignaledException) {
            // A canceled curl ends by a signal; its result is read like any other.
        } catch (SymfonyTimeout $exception) {
            throw new ProcessTimedOutException($exception, new ProcessResult($process));
        }

        return new ProcessResult($process);
    }
}

function closedLocalPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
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

    $this->start = function (array $command): int {
        $port = closedLocalPort();
        $process = proc_open(
            array_map(fn (string $part): string => str_replace('{port}', (string) $port, $part), $command),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            base_path('tests/Fixtures/api'),
            [...getenv(), 'YAK_API_VISITS' => $this->visits],
        );
        $this->processes[] = $process;

        // Tries until the server listens; a server that could not start has exited.
        while (($connection = @fsockopen('127.0.0.1', $port)) === false) {
            if (! proc_get_status($process)['running']) {
                throw new RuntimeException('The test server did not start.');
            }
        }

        fclose($connection);

        return $port;
    };
    $this->server = fn (): int => ($this->start)(['php', '-S', '127.0.0.1:{port}', 'server.php']);
    $this->raw = fn (string $mode): int => ($this->start)(['php', 'raw.php', '{port}', $mode]);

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
        proc_terminate($process, SIGKILL);
        proc_close($process);
    }

    exec('rm -rf ' . escapeshellarg($this->directory));
});

it('sends the parameters, headers and body byte for byte to 127.0.0.1 under the given Host', function (): void {
    $port = ($this->server)();
    $body = json_encode(['q' => "say \"hi\" \\ back\nnew line\r\n", 'u' => 'Zoë €'], JSON_UNESCAPED_UNICODE);
    $odd = "a \"quoted\" \\n \\d value\twith tab \\";

    $get = ($this->send)($port, '/echo?a=1&b=two%20words', headers: ['X-Odd' => $odd, 'X-Empty' => ''], host: 'app.preview.test');
    $post = ($this->send)($port, '/echo', 'POST', $body, ['Content-Type' => 'application/json']);
    $headers = ($this->echoed)($get)['headers'];

    expect($get->status)->toBe(200)
        ->and(($this->echoed)($get)['query'])->toBe('a=1&b=two%20words')
        ->and($headers['HTTP_X_ODD'])->toBe($odd)
        ->and($headers['HTTP_X_EMPTY'])->toBe('')
        ->and($headers['HTTP_HOST'])->toBe('app.preview.test')
        ->and($post->error)->toBeNull()
        ->and(($this->echoed)($post)['method'])->toBe('POST')
        ->and(base64_decode(($this->echoed)($post)['body']))->toBe($body)
        ->and(($this->echoed)($post)['headers']['CONTENT_TYPE'])->toBe('application/json')
        ->and($post->contentType)->toBe('application/json');
});

it('adds no Expect and no form content type of its own, and keeps the ones a person sets', function (): void {
    $port = ($this->server)();
    $body = str_repeat('z', 4000);

    $plain = ($this->echoed)(($this->send)($port, '/echo', 'POST', $body))['headers'];
    $set = ($this->echoed)(($this->send)($port, '/echo', 'POST', $body, ['Content-Type' => 'text/x-test', 'Expect' => 'x-test']))['headers'];

    expect($plain)->not->toHaveKey('CONTENT_TYPE')
        ->and($plain)->not->toHaveKey('HTTP_EXPECT')
        ->and($set['CONTENT_TYPE'])->toBe('text/x-test')
        ->and($set['HTTP_EXPECT'])->toBe('x-test');
});

it('returns a redirect as it is, hides cookie values and keeps repeated header names in order', function (): void {
    $port = ($this->server)();

    $redirect = ($this->send)($port, '/redirect');
    $cookie = ($this->send)($port, '/cookie');
    $cookies = array_values(array_filter($cookie->headers, fn (array $header): bool => strcasecmp($header['name'], 'Set-Cookie') === 0));

    expect($redirect->status)->toBe(302)
        ->and(collect($redirect->headers)->firstWhere('name', 'Location')['value'])->toBe('/visited')
        ->and(file_get_contents($this->visits))->not->toContain('/visited')
        ->and(array_column($cookies, 'value'))->toBe(['[redacted]', '[redacted]'])
        ->and(array_column(array_filter($cookie->headers, fn (array $header): bool => $header['name'] === 'X-Dup'), 'value'))->toBe(['1', '2']);
});

it('cuts a 2 MB text answer at 1 MB on a character boundary', function (): void {
    $result = ($this->send)(($this->server)(), '/big');

    expect($result->isBodyCut)->toBeTrue()
        ->and($result->bodyBytes)->toBe(2097152)
        ->and(strlen($result->body))->toBeBetween(1048573, 1048576)
        ->and(mb_check_encoding($result->body, 'UTF-8'))->toBeTrue();
});

it('gives no body for an answer that is not text or is compressed, and empty text for an empty one', function (): void {
    $port = ($this->server)();

    $png = ($this->send)($port, '/png');
    $gzip = ($this->send)($port, '/gzip');
    $empty = ($this->send)($port, '/nocontent');

    expect($png->body)->toBeNull()
        ->and($png->contentType)->toBe('image/png')
        ->and($png->bodyBytes)->toBe(filesize(base_path('tests/Fixtures/1x1.png')))
        ->and($gzip->body)->toBeNull()
        ->and($gzip->bodyBytes)->toBeGreaterThan(0)
        ->and($empty->status)->toBe(204)
        ->and($empty->body)->toBe('')
        ->and($empty->error)->toBeNull();
});

it('gives timeout when curl reaches its limit and unreachable for a closed port, and removes the call directory', function (): void {
    $this->sandbox->curlSeconds = '0.2';

    $hang = ($this->send)(($this->server)(), '/hang', 'POST', 'body', seconds: 1);

    expect($this->sandbox->config)->toContain("max-time = 1\n")
        ->and($hang->error)->toBe('timeout')
        ->and(($this->send)(closedLocalPort())->error)->toBe('unreachable')
        ->and(glob("{$this->callRoot}/*"))->toBe([]);
});

it('gives timeout and stops curl when the exec itself times out', function (): void {
    $this->sandbox->sendHostSeconds = 0.2;

    $result = ($this->send)(($this->server)(), '/hang', seconds: 30, callId: 'exec-timeout');

    $pgrep = new Process(['pgrep', '-f', "{$this->callRoot}/exec-timeout"]);
    $pgrep->run();

    expect($result->error)->toBe('timeout')
        ->and($pgrep->getOutput())->toBe('')
        ->and(glob("{$this->callRoot}/*"))->toBe([]);
});

it('cancels a running call without waiting for the app', function (): void {
    $port = ($this->server)();
    $isCanceled = false;
    $this->sandbox->whileSending = function () use (&$isCanceled): void {
        if (! $isCanceled && file_exists($this->visits)) {
            $isCanceled = true;
            $this->curl->cancel($this->thread, 'cancel-call');
        }
    };

    $result = ($this->send)($port, '/hang', seconds: 30, callId: 'cancel-call');

    expect($result->error)->toBe('canceled')
        ->and($result->status)->toBeNull();
});

it('honours a cancel that came before the call directory existed', function (): void {
    $port = ($this->server)();
    $this->curl->cancel($this->thread, 'early-call', 5);

    expect($this->sandbox->timeouts['stop'])->toBe(5)
        ->and(substr(sprintf('%o', fileperms("{$this->callRoot}/early-call")), -3))->toBe('700');

    $result = ($this->send)($port, '/echo', 'POST', 'x', callId: 'early-call');

    expect($result->error)->toBe('canceled')
        ->and(file_exists($this->visits))->toBeFalse()
        ->and(file_exists("{$this->callRoot}/early-call"))->toBeFalse();
});

it('does nothing when a call it does not know is cleaned', function (): void {
    $this->sandbox->exec($this->thread, ['bash', '-c', (new ReflectionClassConstant(SandboxCurl::class, 'STOP_SCRIPT'))->getValue(), 'yak-api-stop', $this->callRoot, 'unknown', 'clean']);

    expect(file_exists("{$this->callRoot}/unknown"))->toBeFalse();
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
        ->and(implode("\n", $this->sandbox->commands))->not->toContain($key);
});

it('sends a basic key as HTTP Basic auth and hides it, its user and its password in the answer', function (): void {
    $port = ($this->server)();
    $user = 'user_' . bin2hex(random_bytes(6));
    $password = 'pass_' . bin2hex(random_bytes(6));
    $key = "{$user}:{$password}";

    $result = ($this->send)($port, "/echo?u={$user}&p={$password}", keyConfig: new ApiTestKeyConfig('K', 'c', 'basic', null), key: $key);
    $everything = $result->body . json_encode($result->headers);
    $commands = implode("\n", $this->sandbox->commands);

    expect(($this->echoed)($result)['headers']['HTTP_AUTHORIZATION'])->toBe('Basic [redacted]')
        ->and($everything)->not->toContain($user)
        ->and($everything)->not->toContain($password)
        ->and($everything)->not->toContain(base64_encode($key))
        ->and($commands)->not->toContain(base64_encode($key));
});

it('removes the key and the other secrets in every form the app repeats them in', function (): void {
    $port = ($this->server)();
    $key = 'ab/cd+<&\'"\\' . bin2hex(random_bytes(10));

    $result = ($this->send)($port, '/leak', keyConfig: $this->keyHeader, key: $key);
    $other = ($this->send)($port, '/echo?stored=old-key-9876', secrets: ['old-key-9876']);
    $everything = $result->body . json_encode($result->headers);

    expect($result->error)->toBeNull()
        ->and($result->body)->toContain('[redacted]')
        ->and($everything)->not->toContain(substr($key, 0, 8))
        ->and($other->body)->not->toContain('old-key-9876');

    foreach (SecretRedactor::forms($key) as $form) {
        expect($everything)->not->toContain($form);
    }
});

it('removes a key that straddles the cut or the end of what was read', function (string $edge, int $back, int $repeated): void {
    $port = ($this->server)();
    $key = 'Kq' . bin2hex(random_bytes(20)) . '/+%';
    $readEnd = SandboxCurl::BODY_BYTES + max(array_map('strlen', SecretRedactor::forms($key)));
    $at = ($edge === 'cut' ? SandboxCurl::BODY_BYTES : $readEnd) - $back;

    $result = ($this->send)($port, "/straddle?at={$at}&rep={$repeated}", keyConfig: $this->keyHeader, key: $key);

    expect($result->error)->toBeNull()
        ->and($result->isBodyCut)->toBeTrue()
        ->and($result->body)->not->toContain('Kq')
        ->and(mb_check_encoding($result->body, 'UTF-8'))->toBeTrue()
        ->and(strlen($result->body))->toBeLessThanOrEqual(SandboxCurl::BODY_BYTES);
})->with([
    'the 1 MB cut' => ['cut', 5, 0],
    'three bytes before the end of the read, pulled forward by redaction' => ['read', 3, 3000],
    'twenty bytes before the end of the read, pulled forward by redaction' => ['read', 20, 3000],
]);

it('takes the last header block and tells answers that end early or are not HTTP', function (): void {
    $interim = ($this->send)(($this->raw)('interim'));
    $early = ($this->send)(($this->raw)('early'));
    $garbage = ($this->send)(($this->raw)('garbage'));

    expect($interim->status)->toBe(200)
        ->and($interim->body)->toBe('ok')
        ->and(array_column($interim->headers, 'name'))->toBe(['X-A', 'X-A', 'Content-Length', 'Connection'])
        ->and($early->status)->toBe(200)
        ->and($early->body)->toBe('abc')
        ->and($early->error)->toBe('incomplete')
        ->and($garbage->status)->toBeNull()
        ->and($garbage->error)->toBe('incomplete');
});

it('takes a closed connection without an answer as incomplete and drops a folded cookie line', function (): void {
    $nothing = ($this->send)(($this->raw)('nothing'), '/echo', 'POST', '{"a":1}');
    $folded = ($this->send)(($this->raw)('folded'));

    expect($nothing->status)->toBeNull()
        ->and($nothing->error)->toBe('incomplete')
        ->and(array_column($folded->headers, 'name'))->toBe(['Set-Cookie', 'X-B', 'Content-Length'])
        ->and(json_encode($folded->headers))->not->toContain('hidden');
});

it('gives too_large when the app sends more than the download limit, with or without a length', function (): void {
    $port = ($this->server)();
    $curl = new SandboxCurl($this->sandbox, $this->callRoot, 1048576);

    expect(($this->send)($port, '/big', curl: $curl)->error)->toBe('too_large')
        ->and(($this->send)($port, '/stream', curl: $curl)->error)->toBe('too_large');
});

it('refuses a URL over 64 KB with the key in it without sending', function (): void {
    $input = ApiRequestInput::fromArray([
        'method' => 'GET',
        'path' => '/echo',
        'parameters' => array_map(fn (int $index): array => ['name' => "p{$index}", 'value' => str_repeat('a', 8000), 'isOn' => true], range(1, 8)),
    ]);

    $result = $this->curl->send($this->thread, 'long-url', 3000, $input, new ApiTestKeyConfig('K', 'c', 'query', 'k'), str_repeat('~', 4000), [], 10);

    expect($result->error)->toBe('url_too_large')
        ->and($this->sandbox->commands)->toBe([]);
});

it('refuses a key or secret that cannot be hidden before it runs anything', function (string $placement, ?string $key, array $secrets, string $message): void {
    $config = $key === null ? null : new ApiTestKeyConfig('K', 'c', $placement, $placement === 'header' ? 'X-Api-Key' : null);

    expect(fn () => ($this->send)(3000, keyConfig: $config, key: $key, secrets: $secrets))->toThrow(InvalidArgumentException::class, $message)
        ->and($this->sandbox->commands)->toBe([]);
})->with([
    'short key' => ['header', 'abc', [], 'shorter than 4 characters'],
    'short password of a basic key' => ['basic', 'long_user_name:abc', [], 'shorter than 4 characters'],
    'key that is not ASCII' => ['header', 'abcdé', [], 'A test key can only hold printable ASCII without spaces.'],
    'key with a space' => ['header', 'abc def', [], 'A test key can only hold printable ASCII without spaces.'],
    'short stored secret' => ['header', null, ['xy'], 'shorter than 4 characters'],
]);

it('takes an empty stored secret as nothing to hide', function (): void {
    expect(($this->send)(($this->server)(), secrets: [''])->status)->toBe(200);
});

it('refuses a call id that is not letters, digits and hyphens', function (string $callId): void {
    expect(fn () => ($this->send)(3000, callId: $callId))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->curl->cancel($this->thread, $callId))->toThrow(InvalidArgumentException::class)
        ->and($this->sandbox->commands)->toBe([]);
})->with(['../x', 'a/b', '', str_repeat('a', 65), "a\n"]);

it('sends nothing when the body cannot be put in place', function (Closure $prepare): void {
    $this->sandbox->instead['prepare'] = $prepare;

    expect(fn () => ($this->send)(3000, '/echo', 'POST', 'body'))->toThrow(ApiRequestNotSent::class)
        ->and($this->sandbox->timeouts)->not->toHaveKey('send')
        ->and($this->sandbox->timeouts)->toHaveKey('stop');
})->with([
    'the sandbox fails' => [fn () => throw SandboxCommandFailed::for('test', ProcessFacade::result(exitCode: 1))],
    'the command fails' => [fn () => ProcessFacade::result(exitCode: 1)],
    'the step times out' => [fn () => throw new ProcessTimedOutException(Mockery::mock(SymfonyTimeout::class), ProcessFacade::result())],
]);

it('fails the call and still cleans up when a step around curl breaks', function (string $operation, Closure $broken): void {
    $this->sandbox->instead[$operation] = $broken;

    expect(fn () => ($this->send)(closedLocalPort()))->toThrow(SandboxCommandFailed::class)
        ->and($this->sandbox->timeouts)->toHaveKey('stop');
})->with([
    'the send script cannot set itself up' => ['send', fn () => ProcessFacade::result(exitCode: 125)],
    'the sandbox cannot read the answer' => ['read', fn () => throw SandboxCommandFailed::for('test', ProcessFacade::result(exitCode: 1))],
    'the read command fails' => ['read', fn () => ProcessFacade::result(exitCode: 1)],
    'the read answer has no sections' => ['read', fn () => ProcessFacade::result('nonsense')],
]);

it('removes call directories older than an hour when it starts', function (): void {
    mkdir("{$this->callRoot}/stale", 0700, true);
    mkdir("{$this->callRoot}/fresh", 0700, true);
    touch("{$this->callRoot}/stale", 1);

    ($this->send)(closedLocalPort());

    expect(file_exists("{$this->callRoot}/stale"))->toBeFalse()
        ->and(file_exists("{$this->callRoot}/fresh"))->toBeTrue();
});

it('marks every parameter that can hold the key or an unredacted answer as sensitive', function (): void {
    $names = ['url', 'key', 'secrets', 'forms', 'output', 'raw', 'bytes', 'text', 'result', 'stdin', 'value', 'keyParameter'];

    foreach ((new ReflectionClass(SandboxCurl::class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            if (in_array($parameter->getName(), $names, true)) {
                expect($parameter->getAttributes(SensitiveParameter::class))->not->toBeEmpty("{$method->getName()}({$parameter->getName()})");
            }
        }
    }

    expect((new ReflectionMethod(ApiRequestInput::class, 'url'))->getParameters()[1]->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
});

it('keeps the host timeouts of the calls around curl inside the 40 second reserve of the job', function (): void {
    ($this->send)(closedLocalPort(), '/echo', 'POST', 'body', seconds: 10);

    expect($this->sandbox->timeouts)->toBe(['prepare' => SandboxCurl::PREPARE_SECONDS, 'send' => 10 + SandboxCurl::GRACE_SECONDS, 'read' => SandboxCurl::READ_SECONDS, 'stop' => SandboxCurl::STOP_SECONDS])
        ->and(SandboxCurl::GRACE_SECONDS + SandboxCurl::PREPARE_SECONDS + SandboxCurl::READ_SECONDS + SandboxCurl::STOP_SECONDS)->toBe(SendApiRequestJob::RESERVE_SECONDS);
});
