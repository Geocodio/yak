<?php

namespace App\Services\Walkthroughs;

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\VideoThemeResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hands the requests Yak kept and the video theme to the sandbox, where the recorder films them as request shots.
 *
 * Only requests that Yak made (`created_by = yak`) and kept, in the thread's default app, are exported. Each carries
 * its newest answered response that was not sent to the default branch (`newest`), and `previous` is the newest
 * answered response from the default branch (a `base:` fingerprint, even when it was sent after `newest`) or, when
 * there is none, the newest earlier answered response made with other code (a different fingerprint), so a shot can
 * show before and after. Everything comes from the stored columns, which are
 * already redacted; on top of that the cookie and authorization headers are dropped and the value of a query
 * parameter that looks like a secret becomes `[redacted]`. `shownPaths` are the dotted key paths the response row
 * stored in `shown_paths` (such as `data.0.status`); a path marks its children too.
 *
 * A write at the start of a turn can fail while the sandbox is not up yet; that is logged, and the first kept answer
 * during the recording rewrites the file.
 *
 * The code label follows the fingerprint: `base:<sha>` reads `default branch <first 7 of the sha>`; any other value, or none,
 * reads `this branch` (the fingerprint is a hash of the working tree, not a commit, so no hex is shown).
 */
class WalkthroughExport
{
    public const DIRECTORY = '~/.yak/walkthrough';

    public const DROPPED_HEADERS = ['set-cookie', 'cookie', 'authorization', 'proxy-authorization'];

    public const SECRET_PARAMETER_WORDS = ['key', 'token', 'secret', 'password', 'signature'];

    public const REDACTED = '[redacted]';

    /** Seconds one exec may take; the runner gives a tool call 120 s. */
    public const EXEC_TIMEOUT_SECONDS = 10;

    /** Seconds a write waits for another write of the same thread. */
    public static int $lockWaitSeconds = 10;

    public function __construct(private readonly SandboxManager $sandboxes, private readonly ApiRequests $requests, private readonly VideoThemeResolver $themes) {}

    /**
     * Writes requests.json and theme.json. A failed write is logged and never raised: the turn goes on.
     */
    public function write(Thread $thread): void
    {
        try {
            $theme = $this->themes->resolve((array) config('yak.video.theme'));
            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

            Cache::lock("walkthrough-export:{$thread->id}", 30)->block(self::$lockWaitSeconds, function () use ($thread, $theme, $flags): void {
                $this->put($thread, 'requests.json', json_encode($this->requests($thread), $flags));
                $this->put($thread, 'theme.json', json_encode(['colors' => $theme['colors'], 'fonts' => $theme['fonts']], $flags));
            });
        } catch (Throwable $exception) {
            Log::warning("Walkthrough export failed for thread {$thread->id}: " . $exception->getMessage());
        }
    }

    private function put(Thread $thread, string $file, string|false $json): void
    {
        try {
            $path = self::DIRECTORY . '/' . $file;
            $result = $this->sandboxes->exec($thread, ['sh', '-c', 'install -d -m 700 ' . self::DIRECTORY . " && cat > {$path}.tmp && mv {$path}.tmp {$path}"], stdin: $json === false ? '[]' : $json, timeout: self::EXEC_TIMEOUT_SECONDS);

            if ($result->failed()) {
                Log::warning("Walkthrough export of {$file} failed for thread {$thread->id}: " . trim($result->errorOutput()));
            }
        } catch (Throwable $exception) {
            Log::warning("Walkthrough export of {$file} failed for thread {$thread->id}: " . $exception->getMessage());
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function requests(Thread $thread): array
    {
        $requests = ThreadApiRequest::query()
            ->where('thread_id', $thread->id)
            ->where('created_by', ApiRequestSender::Yak->value)
            ->where('is_kept', true)
            ->where('app', $this->requests->appNamed($thread, null))
            ->orderBy('id')
            ->get();

        $exported = [];

        foreach ($requests as $request) {
            $answered = ThreadApiResponse::query()
                ->where('thread_api_request_id', $request->id)
                ->where('state', ApiResponseState::Answered->value)
                ->orderByDesc('id')
                ->get();

            $isBase = fn (ThreadApiResponse $response): bool => str_starts_with((string) $response->code_fingerprint, 'base:');
            $newest = $answered->first(fn (ThreadApiResponse $response): bool => ! $isBase($response));

            if ($newest === null) {
                continue;
            }

            $isSameRequest = fn (ThreadApiResponse $response): bool => $response->method === $newest->method && $response->path === $newest->path;
            $previous = $answered->first(fn (ThreadApiResponse $response): bool => $isBase($response) && $isSameRequest($response))
                ?? $answered->first(fn (ThreadApiResponse $response): bool => $response->id < $newest->id && $response->code_fingerprint !== $newest->code_fingerprint && $isSameRequest($response));

            $exported[] = [
                'name' => $request->name,
                'method' => $newest->method,
                'path' => $this->redactQuery($newest->path),
                'parameters' => array_map(fn (array $row): array => [
                    'name' => (string) $row['name'],
                    'value' => $this->isSecretName((string) $row['name']) ? self::REDACTED : (string) $row['value'],
                    'isOn' => (bool) $row['isOn'],
                ], $newest->parameters ?? []),
                'keyLabel' => $newest->key_label,
                'newest' => $this->response($newest),
                'previous' => $previous === null ? null : $this->response($previous),
            ];
        }

        return $exported;
    }

    /**
     * @return array<string, mixed>
     */
    private function response(ThreadApiResponse $response): array
    {
        $headers = json_decode((string) $response->response_headers, true);

        return [
            'status' => $response->status,
            'state' => $response->state->value,
            'headers' => array_values(array_filter(
                is_array($headers) ? $headers : [],
                fn (mixed $header): bool => is_array($header) && ! in_array(strtolower((string) ($header['name'] ?? '')), self::DROPPED_HEADERS, true),
            )),
            'body' => $response->response_body,
            'bodyBytes' => $response->body_bytes,
            'isBodyCut' => $response->is_body_cut,
            'contentType' => $response->content_type,
            'durationMs' => $response->duration_ms,
            'codeFingerprint' => $response->code_fingerprint,
            'codeLabel' => $this->codeLabel($response->code_fingerprint),
            'sentAt' => ($response->sent_at ?? $response->created_at)->toIso8601String(),
            'shownPaths' => $response->shown_paths ?? [],
        ];
    }

    public function codeLabel(?string $fingerprint): string
    {
        if ($fingerprint !== null && str_starts_with($fingerprint, 'base:')) {
            return 'default branch ' . substr(substr($fingerprint, 5), 0, 7);
        }

        return 'this branch';
    }

    private function isSecretName(string $name): bool
    {
        foreach (self::SECRET_PARAMETER_WORDS as $word) {
            if (stripos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /** A path may carry its own query string. */
    private function redactQuery(string $path): string
    {
        return preg_replace_callback('/([?&])([^=&#]*)=([^&#]*)/', fn (array $match): string => $match[1] . $match[2] . '=' . ($this->isSecretName(urldecode($match[2])) ? self::REDACTED : $match[3]), $path) ?? $path;
    }
}
