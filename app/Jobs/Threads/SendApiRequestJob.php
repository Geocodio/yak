<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\ApiCallResult;
use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\PreviewManifest;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Exceptions\ApiRequestNotSent;
use App\Exceptions\ApiRequestRefused;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Preview\ThreadPreviewActivity;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewManifestReader;
use App\Support\PreviewHost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one request, once: one try, no release. The payload is the response id and nothing else, and a failure of
 * any kind ends as a sentence on the row, never as an exception that a log or the failed jobs table could print.
 *
 * Time budget of one run: the job may take 340 seconds (the worker allows 360). A request gets the limit of its
 * sender, 300 seconds for a person and 100 for Claude, but never more than what is left of the 340 after making the
 * test key (up to about 170 seconds when the key is made, none when it exists) and a reserve of 40 seconds for the
 * calls around curl. The code fingerprint comes after the key and may take up to 35 seconds (10 waiting for another
 * fingerprint of the thread, 25 for its own work, 20 plus the host's reserve: `CodeFingerprint::LOCK_WAIT_SECONDS` and `TIMEOUT_SECONDS`), which
 * count in the 340 like the key does; a failure or a timeout of it gives no value and the request goes on. A person's
 * request therefore has its 300 seconds when no key was made and the fingerprint was quick, and the sentence for a
 * timeout names the seconds that were used. A worker that is killed leaves the row to the sweep, which ends rows
 * that are still sending after 400 seconds.
 */
class SendApiRequestJob implements ShouldQueue
{
    use Queueable;

    public const PERSON_SECONDS = 300;

    public const YAK_SECONDS = 100;

    public const JOB_SECONDS = 340;

    public const RESERVE_SECONDS = 40;

    private const MINIMUM_SECONDS = 10;

    private int $seconds = 0;

    public int $tries = 1;

    public int $timeout = self::JOB_SECONDS;

    public function __construct(public readonly int $responseId)
    {
        $this->onQueue('yak-api-requests');
    }

    public function handle(ApiRequests $requests): void
    {
        $startedAt = now()->getTimestamp();
        $response = ThreadApiResponse::query()->find($this->responseId);
        $thread = $response === null ? null : Thread::withoutGlobalScopes()->find($response->thread_id);

        if ($response === null || $thread === null || ! $requests->claim($response)) {
            return;
        }

        $requests->publishQuietly($thread);

        try {
            $outcome = $this->send($requests, $thread, $response, $startedAt);
        } catch (ApiRequestNotSent) {
            $outcome = ['The sandbox could not take the request, so nothing was sent.', false];
        } catch (SandboxCommandFailed) {
            $outcome = ['The sandbox went away while the request was sent.', true];
        } catch (TestKeyUnavailable $exception) {
            $outcome = [$exception->getMessage(), false];
        } catch (ApiRequestRefused|InvalidArgumentException) {
            $outcome = ['Yak could not send this request as written.', false];
        } catch (Throwable $exception) {
            Log::warning('An API request job failed.', ['exception' => $exception::class, 'responseId' => $response->id]);
            $outcome = ['Yak could not send this request.', true];
        }

        try {
            if ($outcome instanceof ApiCallResult) {
                $this->store($requests, $response, $outcome);
            } elseif ($outcome !== null) {
                $requests->conclude($response, ApiResponseState::Sending, ApiResponseState::Failed, ['error' => $outcome[1] ? $requests->withMaybeDone($outcome[0], $response) : $outcome[0]]);
            }
        } catch (Throwable $exception) {
            Log::warning('An API request answer could not be stored.', ['exception' => $exception::class, 'responseId' => $response->id]);
            $this->failQuietly($requests, $response, $requests->withMaybeDone('Yak could not store the answer.', $response));
        }

        try {
            $requests->startNext($thread);
        } catch (Throwable $exception) {
            Log::warning('The next API request could not be started.', ['exception' => $exception::class, 'responseId' => $response->id]);
        }

        $requests->publishQuietly($thread);
    }

    /** The row must not stay sending: a second failure is left to the sweep. */
    private function failQuietly(ApiRequests $requests, ThreadApiResponse $response, string $sentence): void
    {
        try {
            $requests->conclude($response, ApiResponseState::Sending, ApiResponseState::Failed, ['error' => $sentence], trim: false);
        } catch (Throwable $exception) {
            Log::warning('An API request could not be ended.', ['exception' => $exception::class, 'responseId' => $response->id]);
        }
    }

    /**
     * @return ApiCallResult|array{0: string, 1: bool}|null the answer, a sentence and whether the app may have acted, or null when the row ended meanwhile
     */
    private function send(ApiRequests $requests, Thread $thread, ThreadApiResponse $response, int $startedAt): ApiCallResult|array|null
    {
        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread) ?? app(ThreadPreviewManifestReader::class)->read($thread)->manifest;
        $apiRequest = $response->request;
        $previewApp = $manifest?->app($apiRequest->app ?? 'default');

        if ($manifest === null || $previewApp === null) {
            return ['The app of this request is not in the preview settings of this branch.', false];
        }

        $keyConfig = null;
        $key = null;

        if ($response->key_label !== null) {
            $keyConfig = $previewApp->api?->testKey($response->key_label);

            if ($keyConfig === null) {
                return ["This branch has no key named {$response->key_label}.", false];
            }

            $key = app(ApiTestKey::class)->value($thread, $keyConfig);
        }

        // A branch switch can leave key files behind, so the stored keys are read whether or not this manifest names keys.
        try {
            $secrets = app(ApiTestKey::class)->allStored($thread);
        } catch (TestKeyUnavailable|SandboxCommandFailed) {
            return ['Yak could not read the stored test keys, so the request was not sent.', false];
        }

        $before = $this->storedFingerprint($thread);
        $fingerprint = app(CodeFingerprint::class)->take($thread);

        // A fingerprint that waited in vain for the lock takes the value another one wrote meanwhile.
        if ($fingerprint === null && ($current = $this->storedFingerprint($thread)) !== $before) {
            $fingerprint = $current;
        }

        if ($fingerprint !== null) {
            ThreadApiResponse::query()->whereKey($response->id)->update(['code_fingerprint' => $fingerprint]);
        }

        $seconds = $this->seconds = $this->secondsFor($response, $startedAt);

        if ($seconds < self::MINIMUM_SECONDS) {
            return ['Making the test key took too long to send the request.', false];
        }

        $input = ApiRequestInput::fromArray([
            'method' => $response->method,
            'path' => $response->path,
            'parameters' => $response->parameters ?? [],
            'headers' => $response->headers ?? [],
            'body' => (string) $response->body,
            'keyLabel' => $response->key_label,
        ]);

        // A cancel that arrives before the sandbox has the call directory does nothing there, so the row is the truth.
        if (! ThreadApiResponse::query()->whereKey($response->id)->where('state', ApiResponseState::Sending->value)->exists()) {
            return null;
        }

        app(ThreadPreviewActivity::class)->record($thread);

        $result = app(SandboxCurl::class)->send(
            $thread,
            $response->public_id,
            $manifest->portFor($previewApp),
            $input,
            $keyConfig,
            $key,
            $secrets,
            $seconds,
            $this->hostFor($thread, $manifest, $previewApp->name, $previewApp->isDefault),
        );

        app(ThreadPreviewActivity::class)->record($thread);

        return $result;
    }

    private function storedFingerprint(Thread $thread): ?string
    {
        return Thread::withoutGlobalScopes()->whereKey($thread->id)->value('code_fingerprint');
    }

    /** The preview hostname of an app that is declared under `apps`; the implicit app has none. */
    private function hostFor(Thread $thread, PreviewManifest $manifest, string $name, bool $isDefault): ?string
    {
        return $manifest->hasDeclaredApps() ? PreviewHost::appHostname(app(ThreadPreviewHosts::class)->hostnameFor($thread), $isDefault ? null : $name) : null;
    }

    private function secondsFor(ThreadApiResponse $response, int $startedAt): int
    {
        $limit = $response->sent_by === ApiRequestSender::Yak ? self::YAK_SECONDS : self::PERSON_SECONDS;

        return min($limit, self::JOB_SECONDS - self::RESERVE_SECONDS - (now()->getTimestamp() - $startedAt));
    }

    private function store(ApiRequests $requests, ThreadApiResponse $response, ApiCallResult $result): void
    {
        $error = match ($result->error) {
            null => null,
            'timeout' => $requests->withMaybeDone('No answer after ' . $this->duration($this->seconds) . '.', $response),
            'unreachable' => 'Yak could not reach the app.',
            'canceled' => $requests->withMaybeDone('Canceled.', $response),
            'too_large' => $requests->withMaybeDone('The answer was too large to handle.', $response),
            'url_too_large' => 'The address is too long to send.',
            'incomplete' => $requests->withMaybeDone('The answer is not complete: the connection broke before it ended.', $response),
            default => 'Yak could not read the answer.',
        };

        $requests->conclude($response, ApiResponseState::Sending, match ($result->error) {
            null => ApiResponseState::Answered,
            'canceled' => ApiResponseState::Canceled,
            default => ApiResponseState::Failed,
        }, [
            'status' => $result->status,
            'response_headers' => $result->headers === [] ? null : json_encode($result->headers, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'response_body' => $result->body,
            'body_bytes' => $result->bodyBytes,
            'cut_bytes' => $result->isBodyCut && $result->body !== null ? max(0, $result->bodyBytes - strlen($result->body)) : 0,
            'is_body_cut' => $result->isBodyCut,
            'content_type' => $result->contentType === null ? null : mb_substr($result->contentType, 0, 255),
            'duration_ms' => $result->durationMilliseconds,
            'error' => $error,
        ]);
    }

    private function duration(int $seconds): string
    {
        return $seconds % 60 === 0 ? ($seconds === 60 ? '1 minute' : intdiv($seconds, 60) . ' minutes') : "{$seconds} seconds";
    }
}
