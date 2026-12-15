<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\ApiCallResult;
use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\PreviewManifest;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\ThreadSandboxState;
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
 * sender, 300 seconds for a person and 100 for Claude, but never more than what is left of the 340 after the steps
 * before curl and a reserve of 40 seconds for the calls around curl: the host's grace for the send exec (5), putting
 * the body in the sandbox (10), reading the answer (15) and stopping the call (10), that is
 * `SandboxCurl::GRACE_SECONDS`, `PREPARE_SECONDS`, `READ_SECONDS` and `STOP_SECONDS`.
 *
 * The steps before curl, in order: the preview settings are read only when they are not cached, with a limit of 20
 * seconds (25 for the host). A key that exists costs one read; a key that is made can cost up to about 215 seconds
 * (a read of 20, a wait for the lock of 90, a second read of 20, the command with 65 including the host's reserve of
 * 5, and a store of 20). Reading every stored key to redact the answer follows and may take up to 20 seconds more.
 * The code fingerprint comes next and may take up to 35 seconds (10 waiting for another fingerprint of the thread,
 * 20 for its own work and 5 of the host's reserve: `CodeFingerprint::LOCK_WAIT_SECONDS` and `TIMEOUT_SECONDS`).
 * Without the settings read the worst case before curl is 270 seconds, which leaves a person's request 30 seconds;
 * with it the worst case is 295 and less than the minimum of 10 seconds is left, so the row ends with a sentence and
 * nothing is sent. A failure or a timeout of the fingerprint gives no value, the response keeps none, and the request
 * goes on. A person's request has its 300 seconds when the steps were quick, and the sentence for a timeout names the
 * seconds that were used. A worker that is killed leaves the row to the sweep, which ends rows that are still sending
 * after 400 seconds.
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

        if ($thread->refresh()->sandbox_state !== ThreadSandboxState::Running) {
            $this->waitForSandbox($requests, $thread, $response);

            return;
        }

        try {
            $outcome = $this->send($requests, $thread, $response, $startedAt);
        } catch (ApiRequestNotSent) {
            $outcome = ['The sandbox could not take the request, so nothing was sent.', false];
        } catch (SandboxCommandFailed) {
            $outcome = ['The sandbox went away while the request was sent.', true];
        } catch (TestKeyUnavailable $exception) {
            $outcome = [$exception->getMessage(), false, 'key'];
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
                $requests->conclude($response, ApiResponseState::Sending, ApiResponseState::Failed, ['error' => $outcome[1] ? $requests->withMaybeDone($outcome[0], $response) : $outcome[0], 'error_kind' => $outcome[2] ?? null]);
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

    /** The sandbox went to sleep between the queue and the claim: the row waits for it like a new one, or ends with a sentence. */
    private function waitForSandbox(ApiRequests $requests, Thread $thread, ThreadApiResponse $response): void
    {
        if ($response->base_branch_port !== null) {
            $this->failQuietly($requests, $response, 'The sandbox was not running, so the default branch could not be reached.');
            $requests->publishQuietly($thread);

            return;
        }

        try {
            if ($requests->returnToWaiting($response)) {
                $requests->advance($thread);
            }
        } catch (Throwable $exception) {
            Log::warning('An API request could not wait for its sandbox.', ['exception' => $exception::class, 'responseId' => $response->id]);

            foreach ([ApiResponseState::Waiting, ApiResponseState::Sending] as $state) {
                $this->failQuietly($requests, $response, 'The sandbox was asleep, so the request was not sent.', $state);
            }
        }

        $requests->publishQuietly($thread);
    }

    /** The row must not stay sending: a second failure is left to the sweep. */
    private function failQuietly(ApiRequests $requests, ThreadApiResponse $response, string $sentence, ApiResponseState $from = ApiResponseState::Sending): void
    {
        try {
            $requests->conclude($response, $from, ApiResponseState::Failed, ['error' => $sentence], trim: false);
        } catch (Throwable $exception) {
            Log::warning('An API request could not be ended.', ['exception' => $exception::class, 'responseId' => $response->id]);
        }
    }

    /**
     * @return ApiCallResult|array{0: string, 1: bool, 2?: string}|null the answer, a sentence and whether the app may have acted, or null when the row ended meanwhile
     */
    private function send(ApiRequests $requests, Thread $thread, ThreadApiResponse $response, int $startedAt): ApiCallResult|array|null
    {
        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread) ?? app(ThreadPreviewManifestReader::class)->read($thread, 20)->manifest;
        $apiRequest = $response->request;
        $previewApp = $manifest?->app($apiRequest->app ?? 'default');

        // A request stored before the manifest declared apps carries the name `default`; it belongs to the default app.
        if ($previewApp === null && $manifest !== null && ($apiRequest->app ?? 'default') === 'default') {
            $previewApp = $manifest->app(null);
        }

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

        $fingerprint = $response->base_branch_port === null ? app(CodeFingerprint::class)->take($thread) : null;

        if ($fingerprint !== null) {
            ThreadApiResponse::query()->whereKey($response->id)->update(['code_fingerprint' => $fingerprint]);
        }

        $seconds = $this->seconds = $this->secondsFor($response, $startedAt);

        if ($seconds < self::MINIMUM_SECONDS) {
            return ['Preparing the request took too long, so it was not sent.', false];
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
            $response->base_branch_port ?? $manifest->portFor($previewApp),
            $input,
            $keyConfig,
            $key,
            $secrets,
            $seconds,
            $response->base_branch_port === null ? $this->hostFor($thread, $manifest, $previewApp->name, $previewApp->isDefault) : null,
        );

        app(ThreadPreviewActivity::class)->record($thread);

        return $result;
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
            'content_type' => $result->contentType === null ? null : mb_substr(mb_scrub($result->contentType), 0, 255),
            'duration_ms' => $result->durationMilliseconds,
            'error' => $error,
            'error_kind' => $result->error === 'timeout' ? 'timeout' : null,
        ]);
    }

    private function duration(int $seconds): string
    {
        return $seconds % 60 === 0 ? ($seconds === 60 ? '1 minute' : intdiv($seconds, 60) . ' minutes') : "{$seconds} seconds";
    }
}
