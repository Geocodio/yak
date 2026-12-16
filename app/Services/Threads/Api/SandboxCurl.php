<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiCallResult;
use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\ApiRequestNotSent;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use InvalidArgumentException;

/**
 * Sends one request with `curl` inside the thread's sandbox. The request, with the test key, goes in
 * through a curl config on stdin, so the key is in no argument, no file and no log. Every script runs
 * under bash: `ulimit -f` counts blocks of 1024 bytes there and 512 in sh.
 *
 * The answer is read, redacted and cut here, before anything leaves this class.
 */
class SandboxCurl
{
    public const DIRECTORY = '/tmp/yak-api';

    public const BODY_BYTES = 1048576;

    public const HEADER_BYTES = 65536;

    public const DOWNLOAD_LIMIT_BYTES = 104857600;

    private const MAXIMUM_URL_BYTES = 65536;

    /** Host seconds beyond curl's own limit before the send exec is given up. */
    public const GRACE_SECONDS = 5;

    /** Host seconds for putting the body in the sandbox. */
    public const PREPARE_SECONDS = 10;

    /** Host seconds for reading the answer back. */
    public const READ_SECONDS = 15;

    /** Host seconds for stopping a call and removing its directory. */
    public const STOP_SECONDS = 10;

    private const CALL_ID = '/\A[A-Za-z0-9-]{1,64}\z/D';

    /** Arguments: base directory, call id, file size limit in blocks of 1024 bytes. The config is stdin. */
    private const CURL_SCRIPT = <<<'BASH'
umask 077
d="$1/$2"
mkdir -p "$1" "$d" || exit 125
find "$1" -mindepth 1 -maxdepth 1 -type d -mmin +60 -exec rm -rf {} + 2>/dev/null
echo $$ > "$d/pid" || exit 125
[ -e "$d/canceled" ] && exit 143
ulimit -f "$3" || exit 125
exec curl -q -K - --stderr "$d/stderr"
BASH;

    /**
     * Arguments: base directory, call id, `cancel` or `clean`. Stops the curl of this call. `cancel` makes the
     * directory when it is not there yet (as the send script does) and leaves the `canceled` marker the send
     * script honours; `clean` removes the directory and does nothing for a call it does not know.
     */
    private const STOP_SCRIPT = <<<'BASH'
d="$1/$2"
if [ "$3" = cancel ]; then
  umask 077
  mkdir -p "$1" "$d" || exit 0
  : > "$d/canceled"
else
  [ -d "$d" ] || exit 0
fi
pid=
[ -r "$d/pid" ] && read -r pid < "$d/pid"
case "$pid" in ''|*[!0-9]*) pid= ;; esac
if [ -n "$pid" ]; then
  i=0
  while [ "$i" -lt 20 ]; do
    args=$(ps -o args= -p "$pid" 2>/dev/null) || break
    case "$args" in
      *"$d/stderr"*) kill "$pid" 2>/dev/null; break ;;
      *"$2"*) sleep 0.1; i=$((i + 1)) ;;
      *) break ;;
    esac
  done
fi
[ "$3" = clean ] && rm -rf -- "$d"
exit 0
BASH;

    /** Arguments: base directory, call id, header bytes, body bytes. Prints base64 lines. */
    private const READ_SCRIPT = <<<'BASH'
d="$1/$2"
[ -e "$d/canceled" ] && echo C
for f in response-headers response-body; do
  case "$f" in response-headers) n="$3" ;; *) n="$4" ;; esac
  printf '%s %s ' "$f" "$(wc -c < "$d/$f" 2>/dev/null | tr -d ' ')"
  { head -c "$n" "$d/$f" 2>/dev/null | base64 | tr -d '\n'; } || true
  echo
done
BASH;

    public function __construct(
        private SandboxManager $sandboxes,
        private string $directory = self::DIRECTORY,
        private int $downloadLimitBytes = self::DOWNLOAD_LIMIT_BYTES,
    ) {}

    /**
     * `$seconds` must stay under 60 minutes: a call directory older than that is removed by the next send.
     *
     * @param  list<string>  $secrets  every value to remove from the answer; the key sent is added
     *
     * @throws ApiRequestNotSent when the request body could not be put in the sandbox: nothing was sent
     * @throws SandboxCommandFailed when the sandbox cannot run the scripts
     */
    public function send(
        Thread $thread,
        string $callId,
        int $port,
        ApiRequestInput $input,
        ?ApiTestKeyConfig $keyConfig,
        #[\SensitiveParameter] ?string $key,
        #[\SensitiveParameter] array $secrets,
        int $seconds,
        ?string $host = null,
    ): ApiCallResult {
        $this->assertCallId($callId);

        $keyParameter = $key !== null && $keyConfig?->placement === 'query' && $keyConfig->name !== null ? ['name' => $keyConfig->name, 'value' => $key] : null;
        $url = $input->url($port, $keyParameter);

        if (strlen($url) > self::MAXIMUM_URL_BYTES) {
            return ApiCallResult::failed('url_too_large');
        }

        $config = $this->config($url, $input, $keyConfig, $key, $seconds, $host, "{$this->directory}/{$callId}");
        $secrets = array_values(array_filter([...$secrets, $key, ...self::basicForms($keyConfig, $key)], fn (?string $secret): bool => $secret !== null));

        if ($key !== null && preg_match('/\A[\x21-\x7E]+\z/D', $key) !== 1) {
            throw new InvalidArgumentException('A test key can only hold printable ASCII without spaces.');
        }

        foreach ($secrets as $secret) {
            if ($secret !== '' && strlen($secret) < 4) {
                throw new InvalidArgumentException('A test key or secret shorter than 4 characters cannot be hidden.');
            }
        }

        try {
            if ($input->body !== '') {
                try {
                    $prepared = $this->run($thread, 'prepare', 'umask 077; mkdir -p "$1" "$1/$2" && cat > "$1/$2/request-body"', [$this->directory, $callId], $input->body, self::PREPARE_SECONDS);
                } catch (ProcessTimedOutException|SandboxCommandFailed) {
                    throw new ApiRequestNotSent('Sandbox prepare request failed: the sandbox did not take the body.');
                }

                if ($prepared->failed()) {
                    throw ApiRequestNotSent::notTaken('prepare request', $prepared);
                }
            }

            $result = $this->run($thread, 'send', self::CURL_SCRIPT, [$this->directory, $callId, (string) intdiv($this->downloadLimitBytes, 1024)], $config, $seconds + self::GRACE_SECONDS);

            if ($result->exitCode() === 125) {
                throw SandboxCommandFailed::for('send request', $result);
            }

            return $this->answer($thread, $callId, $result, $secrets);
        } catch (ProcessTimedOutException) {
            return ApiCallResult::failed('timeout');
        } finally {
            $this->stop($thread, $callId, 'clean');
        }
    }

    /** Marks the call as canceled and stops its curl. A cancel that comes before the send made its directory makes it, so the send then does not run. */
    public function cancel(Thread $thread, string $callId, int $stopSeconds = self::STOP_SECONDS): void
    {
        $this->assertCallId($callId);
        $this->stop($thread, $callId, 'cancel', $stopSeconds);
    }

    private function assertCallId(string $callId): void
    {
        if (preg_match(self::CALL_ID, $callId) !== 1) {
            throw new InvalidArgumentException('The call id can only hold letters, digits and hyphens, at most 64.');
        }
    }

    /** The sandbox may be gone by now; then so is the directory. */
    private function stop(Thread $thread, string $callId, string $mode, int $seconds = self::STOP_SECONDS): void
    {
        try {
            $this->run($thread, 'stop', self::STOP_SCRIPT, [$this->directory, $callId, $mode], null, $seconds);
        } catch (SandboxCommandFailed|ProcessTimedOutException) {
        }
    }

    /** @param  list<string>  $arguments */
    private function run(Thread $thread, string $operation, string $script, array $arguments, #[\SensitiveParameter] ?string $stdin = null, int $timeout = self::READ_SECONDS): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['bash', '-c', $script, "yak-api-{$operation}", ...$arguments], $stdin, [], $timeout);
    }

    /** The curl config for one call. It holds the key, so it never leaves this method except as stdin. */
    /**
     * A Basic key travels base64 encoded, and an answer can echo its user or its password alone: each is hidden too.
     * A part too short to hide makes the send refuse, like any other short secret.
     *
     * @return list<string>
     */
    private static function basicForms(?ApiTestKeyConfig $keyConfig, #[\SensitiveParameter] ?string $key): array
    {
        if ($key === null || $keyConfig?->placement !== 'basic') {
            return [];
        }

        return array_values(array_filter([base64_encode($key), ...explode(':', $key, 2)], fn (string $part): bool => $part !== ''));
    }

    private function config(#[\SensitiveParameter] string $url, ApiRequestInput $input, ?ApiTestKeyConfig $keyConfig, #[\SensitiveParameter] ?string $key, int $seconds, ?string $host, string $callDirectory): string
    {
        $headers = [];

        if ($host !== null) {
            $headers[] = ['Host', $host];
        }

        foreach ($input->headers as $header) {
            if ($header['isOn']) {
                $headers[] = [$header['name'], $header['value']];
            }
        }

        if ($key !== null && $keyConfig !== null) {
            if ($keyConfig->placement === 'header' && $keyConfig->name !== null) {
                $headers[] = [$keyConfig->name, $key];
            } elseif ($keyConfig->placement === 'bearer') {
                $headers[] = ['Authorization', "Bearer {$key}"];
            } elseif ($keyConfig->placement === 'basic') {
                $headers[] = ['Authorization', 'Basic ' . base64_encode($key)];
            }
        }

        $hasBody = $input->body !== '';
        $isSet = fn (string $name): bool => array_filter($headers, fn (array $header): bool => strcasecmp($header[0], $name) === 0) !== [];
        $lines = [
            'silent',
            'globoff',
            'path-as-is',
            'proto = "=http"',
            'noproxy = "*"',
            'connect-timeout = 10',
            'max-time = ' . $seconds,
            'max-filesize = ' . $this->downloadLimitBytes,
            'request = ' . $this->quote($input->method),
            'url = ' . $this->quote($url),
            'output = ' . $this->quote("{$callDirectory}/response-body"),
            'dump-header = ' . $this->quote("{$callDirectory}/response-headers"),
            'write-out = ' . $this->quote("%{http_code} %{time_total}\n"),
        ];

        if ($hasBody || in_array($input->method, ['POST', 'PUT', 'PATCH'], true)) {
            $lines[] = 'data-binary = ' . $this->quote($hasBody ? "@{$callDirectory}/request-body" : '');

            if (! $isSet('Content-Type')) {
                $lines[] = 'header = "Content-Type:"';
            }
        }

        if (! $isSet('Expect')) {
            $lines[] = 'header = "Expect:"';
        }

        foreach ($headers as [$name, $value]) {
            $lines[] = 'header = ' . $this->quote($value === '' ? "{$name};" : "{$name}: {$value}");
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * A value for a curl config line, quoted for the rules of curl's config parser: inside double
     * quotes `\\`, `\"`, `\t`, `\n`, `\r` and `\v` are escapes, and a backslash before another letter
     * is dropped, so every backslash is doubled. A value can never end the line it is on.
     */
    private function quote(#[\SensitiveParameter] string $value): string
    {
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('A curl config value cannot hold a null byte.');
        }

        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r', "\v" => '\\v']) . '"';
    }

    /** @param  list<string>  $secrets */
    private function answer(Thread $thread, string $callId, #[\SensitiveParameter] ProcessResult $result, #[\SensitiveParameter] array $secrets): ApiCallResult
    {
        $forms = array_merge([], ...array_map(SecretRedactor::forms(...), $secrets));
        $margin = $forms === [] ? 0 : max(array_map('strlen', $forms));
        $bodyLimit = self::BODY_BYTES + $margin;

        $read = $this->run($thread, 'read', self::READ_SCRIPT, [$this->directory, $callId, (string) self::HEADER_BYTES, (string) $bodyLimit]);

        if ($read->failed()) {
            throw SandboxCommandFailed::for('read answer', $read);
        }

        $isCanceled = str_starts_with($read->output(), "C\n");
        [$headerBytes, $headerRead] = $this->section($read->output(), 'response-headers');
        [$bodyBytes, $bodyRead] = $this->section($read->output(), 'response-body');

        [$status, $headers] = $this->parseHeaders($headerRead, $headerBytes > strlen($headerRead), $forms);
        [$httpCode, $durationMilliseconds] = $this->writeOut($result->output());
        $status ??= $httpCode;

        $error = match (true) {
            $isCanceled => 'canceled',
            $result->exitCode() === 0 => null,
            $result->exitCode() === 28 => 'timeout',
            in_array($result->exitCode(), [23, 63, 153], true) => 'too_large',
            $status === null && in_array($result->exitCode(), [6, 7], true) => 'unreachable',
            default => 'incomplete',
        };

        $contentType = null;
        $isEncoded = false;

        foreach ($headers as $header) {
            $name = strtolower($header['name']);
            $contentType ??= $name === 'content-type' ? $header['value'] : null;
            $isEncoded = $isEncoded || ($name === 'content-encoding' && ! in_array(strtolower(trim($header['value'])), ['', 'identity'], true));
        }

        $isPartial = $bodyBytes > strlen($bodyRead);
        [$body, $isBodyCut] = $isEncoded ? [null, false] : $this->text($bodyRead, $isPartial, $forms);

        return new ApiCallResult($status, $headers, $body, $bodyBytes, $isBodyCut || $bodyBytes > self::BODY_BYTES, $contentType, $durationMilliseconds, $error);
    }

    /**
     * The size and the bytes of one file from the read script.
     *
     * @return array{0: int, 1: string}
     */
    private function section(#[\SensitiveParameter] string $output, string $name): array
    {
        if (preg_match('/^' . preg_quote($name, '/') . ' (\d*) ([A-Za-z0-9+\/=]*)$/m', $output, $match) !== 1) {
            throw new SandboxCommandFailed("Sandbox read answer failed: the {$name} section is missing.");
        }

        $decoded = base64_decode($match[2], true);

        if ($decoded === false) {
            throw new SandboxCommandFailed("Sandbox read answer failed: the {$name} section cannot be decoded.");
        }

        return [(int) $match[1], $decoded];
    }

    /** @return array{0: ?int, 1: ?int} */
    private function writeOut(#[\SensitiveParameter] string $output): array
    {
        if (preg_match('/^(\d{3}) (\d+(?:\.\d+)?)\s*$/m', $output, $match) !== 1) {
            return [null, null];
        }

        return [(int) $match[1] === 0 ? null : (int) $match[1], (int) floor((float) $match[2] * 1000)];
    }

    /**
     * The last header block counts: a `100 Continue` or a redirect-less interim answer comes first.
     * Names repeat and keep their order. `Set-Cookie` values are removed, every other value is redacted.
     *
     * @param  list<string>  $forms
     * @return array{0: ?int, 1: list<array{name: string, value: string}>}
     */
    private function parseHeaders(#[\SensitiveParameter] string $raw, bool $isPartial, #[\SensitiveParameter] array $forms): array
    {
        $raw = SecretRedactor::redactExact($raw, $forms);
        $lines = preg_split('/\r?\n/', $raw) ?: [];

        if ($isPartial) {
            array_pop($lines);
        }

        $status = null;
        $headers = [];
        $isCookie = false;

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                [$status, $headers, $isCookie] = [(int) $match[1], [], false];

                continue;
            }

            if (($line[0] === ' ' || $line[0] === "\t") && $headers !== []) {
                if ($isCookie) {
                    continue;
                }

                $last = array_key_last($headers);
                $headers[$last] = ['name' => $headers[$last]['name'], 'value' => $headers[$last]['value'] . ' ' . trim($line)];

                continue;
            }

            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = trim($name);
                $isCookie = strcasecmp($name, 'Set-Cookie') === 0;
                $headers[] = ['name' => $name, 'value' => $isCookie ? SecretRedactor::REPLACEMENT : trim($value)];
            }
        }

        return [$status, $headers];
    }

    /**
     * The body as redacted text, cut at 1 MB at a character boundary, or null when the bytes that were
     * read are not text. Order: decide on the bytes read, redact, drop what a cut read leaves of a
     * secret at its end, then cut. The read holds at least the longest form of a secret more than 1 MB,
     * so a secret that ends after 1 MB is redacted before the cut.
     *
     * @param  list<string>  $forms
     * @return array{0: ?string, 1: bool}
     */
    private function text(#[\SensitiveParameter] string $bytes, bool $isPartial, #[\SensitiveParameter] array $forms): array
    {
        if ($isPartial) {
            $bytes = $this->withoutIncompleteCharacter($bytes);
        }

        if (str_contains($bytes, "\0") || ! mb_check_encoding($bytes, 'UTF-8')) {
            return [null, false];
        }

        $text = SecretRedactor::redactExact($bytes, $forms);

        if ($isPartial) {
            $text = $this->withoutSecretStart($text, $forms);
        }

        $isCut = $isPartial || strlen($text) > self::BODY_BYTES;

        return [mb_strcut($text, 0, self::BODY_BYTES, 'UTF-8'), $isCut];
    }

    /** Removes a last character that the read cut in two. */
    private function withoutIncompleteCharacter(#[\SensitiveParameter] string $bytes): string
    {
        $length = strlen($bytes);

        for ($back = 1; $back <= min(3, $length); $back++) {
            $byte = ord($bytes[$length - $back]);

            if ($byte < 0x80) {
                return $bytes;
            }

            if ($byte >= 0xC0) {
                $needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);

                return $needed > $back ? substr($bytes, 0, $length - $back) : $bytes;
            }
        }

        return $bytes;
    }

    /**
     * When the read stopped inside a secret, the text ends with the start of one of its forms. That
     * start is removed, however short it is.
     *
     * @param  list<string>  $forms
     */
    private function withoutSecretStart(#[\SensitiveParameter] string $text, #[\SensitiveParameter] array $forms): string
    {
        $longest = 0;

        foreach ($forms as $form) {
            $tail = substr($text, -(strlen($form) - 1));

            for ($position = strpos($tail, $form[0]); $position !== false; $position = strpos($tail, $form[0], $position + 1)) {
                if (str_starts_with($form, substr($tail, $position))) {
                    $longest = max($longest, strlen($tail) - $position);

                    break;
                }
            }
        }

        return $longest === 0 ? $text : substr($text, 0, -$longest);
    }
}
