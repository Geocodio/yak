<?php

namespace App\Services\Threads\Preview;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Models\Thread;
use App\Prompts\ApiRequestRules;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadChangeTotals;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Starts and watches a thread's dev server from its `.yak/preview.yml`. The
 * state lives in the cache: it is only a hint for the waking page and panel,
 * the health probe is the truth.
 */
class ThreadPreviewDevServer
{
    private const STATE_TTL_SECONDS = 3600;

    private const READY_SECONDS = 30;

    private const LOG_PATH = '/tmp/yak-preview.log';

    private const LOG_LINES = 40;

    public function __construct(
        private SandboxManager $sandboxes,
        private ThreadPreviewManifestReader $reader,
    ) {}

    public function probe(Thread $thread, ?PreviewManifest $manifest = null): bool
    {
        $manifest ??= $this->reader->read($thread)->manifest;

        return $manifest !== null && $this->runProbe($thread, $manifest)->successful();
    }

    /**
     * Returns the state (ready, starting, failing, no_manifest or invalid_manifest)
     * and, when the dev server is down, starts it once in the background.
     *
     * A failed cold start stays failing until someone retries it or a turn ends,
     * so a page that reloads on failure does not run `cold_start` over and over.
     */
    public function ensureStarted(Thread $thread, bool $retryFailure = false): string
    {
        $result = $this->reader->read($thread);

        if ($result->manifest !== null) {
            $this->cacheManifest($thread, $result->manifest);
        }

        if ($result->manifest === null) {
            $this->recordApp($thread, false);

            return $this->remember($thread, $result->status === 'invalid' ? 'invalid_manifest' : 'no_manifest', $result->error);
        }

        if ($this->probe($thread, $result->manifest)) {
            return $this->remember($thread, 'ready', port: $result->manifest->defaultPort());
        }

        if ($result->manifest->coldStart === '') {
            return $this->remember($thread, 'failing', 'The dev server is not answering and preview.yml has no cold_start.');
        }

        if (! $retryFailure && $this->state($thread) === 'failing') {
            return 'failing';
        }

        $window = $result->manifest->coldStartTimeoutSeconds + 60;

        if (Cache::add($this->key('starting', $thread), true, $window)) {
            $this->remember($thread, 'starting');
            StartThreadPreviewJob::dispatch($thread);
        }

        return $this->state($thread);
    }

    /** True while a cold start is queued or running; the sandbox is not paused under it. */
    public function isStarting(Thread $thread): bool
    {
        return Cache::has($this->key('starting', $thread));
    }

    /**
     * Starts the dev server in the background after a turn left changes in the tree, so the first
     * Preview open finds it running. The files of an idea never count as changes, so an idea is read after every
     * turn: that is how its page learns of an app. Never throws: a failure here must not touch the turn's finish.
     */
    public function warmAfterTurn(Thread $thread): void
    {
        try {
            if ($thread->is_idea || ThreadChangeTotals::forThread($thread)['changedFiles'] > 0) {
                $this->ensureStarted($thread);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The port and cold_start the last manifest read found, for the waking card. Nulls until a read happened.
     *
     * @return array{port: ?int, coldStart: ?string}
     */
    public function manifestHint(Thread $thread): array
    {
        $hint = Cache::get($this->key('manifest', $thread));

        return ['port' => $hint['port'] ?? null, 'coldStart' => ($hint['coldStart'] ?? '') !== '' ? $hint['coldStart'] : null];
    }

    public function cacheManifest(Thread $thread, PreviewManifest $manifest): void
    {
        Cache::put($this->key('manifest', $thread), ['port' => $manifest->defaultPort(), 'coldStart' => $manifest->coldStart, 'manifest' => $manifest->toArray()], self::STATE_TTL_SECONDS);
        $this->recordApp($thread, true);
    }

    /** Whether the thread's own checkout has an app to preview, also while its sandbox sleeps. Before the first read the settings of its repository answer. */
    public function hasApp(Thread $thread): bool
    {
        return $thread->has_preview_app ?? ($this->cachedManifest($thread) ?? ApiRequestRules::storedManifest($thread)) !== null;
    }

    private function recordApp(Thread $thread, bool $hasApp): void
    {
        if ($thread->has_preview_app === $hasApp) {
            return;
        }

        Thread::withoutGlobalScopes()->whereKey($thread->getKey())->toBase()->update(['has_preview_app' => $hasApp]);
        $thread->setAttribute('has_preview_app', $hasApp)->syncOriginalAttribute('has_preview_app');
    }

    /**
     * Reads `.yak/preview.yml` again after the working tree changed under a
     * running dev server, so the cached apps and ports follow the checkout.
     */
    public function refreshManifest(Thread $thread): void
    {
        $manifest = $this->reader->read($thread)->manifest;

        if ($manifest === null) {
            Cache::forget($this->key('manifest', $thread));
            $this->recordApp($thread, false);

            return;
        }

        $this->cacheManifest($thread, $manifest);
    }

    /** The manifest the last read found, or null until a read happened. */
    public function cachedManifest(Thread $thread): ?PreviewManifest
    {
        $hint = Cache::get($this->key('manifest', $thread));

        return is_array($hint['manifest'] ?? null) ? PreviewManifest::fromArray($hint['manifest']) : null;
    }

    /**
     * Whether a name is an app of the cached manifest. While no manifest is cached any plain app name passes, and the
     * send itself ends with a sentence when the app is not there.
     */
    public function declaresApp(Thread $thread, string $app): bool
    {
        $manifest = $this->cachedManifest($thread);

        return $manifest === null ? preg_match('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $app) === 1 : $manifest->app($app) !== null;
    }

    /**
     * Drops the remembered state and error so the next read is `starting`. The cached
     * manifest stays until the next read of the sandbox replaces it.
     */
    public function forgetState(Thread $thread): void
    {
        Cache::forget($this->key('state', $thread));
        Cache::forget($this->key('error', $thread));
    }

    public function state(Thread $thread): string
    {
        return Cache::get($this->key('state', $thread), 'starting');
    }

    /**
     * The states of several threads in one cache read, keyed by thread id.
     *
     * @param  iterable<Thread>  $threads
     * @return array<int, string>
     */
    public function states(iterable $threads): array
    {
        $keys = [];

        foreach ($threads as $thread) {
            $keys[$thread->id] = $this->key('state', $thread);
        }

        $found = Cache::many(array_values($keys));
        $states = [];

        foreach ($keys as $id => $key) {
            $states[$id] = $found[$key] ?? 'starting';
        }

        return $states;
    }

    public function error(Thread $thread): ?string
    {
        return Cache::get($this->key('error', $thread));
    }

    /** @return list<string> */
    public function logTail(Thread $thread): array
    {
        return Cache::get($this->key('log', $thread), []);
    }

    /**
     * Runs `cold_start` in the background and waits for the probe; one run per thread at a time. A sandbox
     * paused before or during the run leaves the state forgotten, so the next Preview open wakes it and starts again.
     * The log tail is saved after every failed probe, so the waking card shows live output.
     */
    public function runColdStart(Thread $thread): void
    {
        $lock = Cache::lock($this->key('start', $thread), 600);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($thread->refresh()->sandbox_state !== ThreadSandboxState::Running) {
                $this->forgetState($thread);

                return;
            }

            $manifest = $this->reader->read($thread)->manifest;

            if ($manifest === null || $manifest->coldStart === '') {
                return;
            }

            Cache::forget($this->key('log', $thread));

            $this->sandboxes->exec($thread, [
                'bash', '-lc', 'nohup setsid bash -lc "$1" > ' . self::LOG_PATH . ' 2>&1 < /dev/null &', '_', $manifest->coldStart,
            ]);

            $this->awaitHealthy($thread, $manifest);
        } catch (SandboxCommandFailed $failure) {
            if (! $this->sandboxWentToSleep($thread, $failure)) {
                throw $failure;
            }

            $this->forgetState($thread);
        } finally {
            Cache::forget($this->key('starting', $thread));
            $lock->release();
        }
    }

    /**
     * True when the sandbox was paused or stopped under the cold start, which is no fault of the dev server:
     * the next Preview open wakes the sandbox and starts it again.
     */
    private function sandboxWentToSleep(Thread $thread, SandboxCommandFailed $failure): bool
    {
        return $thread->refresh()->sandbox_state !== ThreadSandboxState::Running
            || preg_match('/frozen|not running/i', $failure->getMessage()) === 1;
    }

    private function awaitHealthy(Thread $thread, PreviewManifest $manifest): void
    {
        $deadline = now()->addSeconds($manifest->coldStartTimeoutSeconds);
        $attempt = 0;

        do {
            $attempt++;
            $probe = $this->runProbe($thread, $manifest);

            if ($probe->successful()) {
                $this->remember($thread, 'ready', port: $manifest->defaultPort());
                $this->captureLog($thread);

                return;
            }

            $this->captureLog($thread, $this->probeLine($manifest, $probe, $attempt));
            Sleep::for(1)->second();
        } while (now()->lessThan($deadline));

        $this->captureLog($thread, $this->probeLine($manifest, $probe, $attempt));
        $this->remember($thread, 'failing', trim($probe->errorOutput() . "\n" . $probe->output()) ?: 'The dev server never answered the health probe.');
    }

    private function runProbe(Thread $thread, PreviewManifest $manifest): ProcessResult
    {
        return $this->sandboxes->exec($thread, [
            'curl', '-fsS', '-o', '/dev/null', '--max-time', (string) $manifest->healthProbeTimeoutSeconds,
            'http://127.0.0.1:' . $manifest->defaultPort() . $manifest->healthProbePath,
        ]);
    }

    /** One line for the waking card that names the URL Yak checks and why the check failed. */
    private function probeLine(PreviewManifest $manifest, ProcessResult $probe, int $attempt): string
    {
        $reason = preg_replace('/^curl: \(\d+\)\s*/', '', trim(strtok($probe->errorOutput(), "\n") ?: '')) ?: 'no answer';

        return "Checking http://127.0.0.1:{$manifest->defaultPort()}{$manifest->healthProbePath}: {$reason} (attempt {$attempt})";
    }

    /**
     * Saves the dev server log tail, with an optional status line after it, for the waking card. An app
     * can log a query string, so the stored test keys are removed from the tail, whether or not the manifest names keys.
     * When they cannot be read the tail is replaced by one line that says so: it is never shown unchecked.
     */
    private function captureLog(Thread $thread, ?string $statusLine = null): void
    {
        $output = rtrim($this->sandboxes->exec($thread, ['tail', '-n', (string) self::LOG_LINES, self::LOG_PATH])->output());

        try {
            // The stored keys go first: the general patterns could otherwise replace a part of a key and leave the rest readable.
            // A branch switch can leave key files behind, so they are read whether or not this manifest names keys.
            $output = SecretRedactor::redactExact($output, array_merge([], ...array_map(SecretRedactor::forms(...), app(ApiTestKey::class)->allStored($thread))));
        } catch (TestKeyUnavailable|SandboxCommandFailed) {
            $output = 'The log is not shown: the test keys could not be read to hide them.';
        }

        $lines = $output === '' ? [] : array_slice(explode("\n", $output), -self::LOG_LINES);

        if ($statusLine !== null) {
            $lines[] = SecretRedactor::redact($statusLine);
        }

        Cache::put($this->key('log', $thread), $lines, self::STATE_TTL_SECONDS);
    }

    /**
     * The port of a dev server that answered its probe within the last
     * READY_SECONDS and has not been stopped or paused since, so a burst of
     * requests skips the probe.
     */
    public function readyPort(Thread $thread): ?int
    {
        $ready = $this->lastReady($thread);

        return $ready !== null && $ready['at'] > now()->getTimestamp() - self::READY_SECONDS ? $ready['port'] : null;
    }

    /**
     * The port of a dev server that answered its last probe, however long ago, and has not been stopped or paused since.
     * A request is served from it while a new probe runs: a page that loads across the expiry would otherwise get the
     * waking page in place of its scripts, and stay blank. The caller checks that the state is still ready.
     */
    public function lastReadyPort(Thread $thread): ?int
    {
        return $this->lastReady($thread)['port'] ?? null;
    }

    /** @return array{port: int, at: int}|null */
    private function lastReady(Thread $thread): ?array
    {
        $ready = Cache::get($this->key('ready', $thread));

        if (! is_array($ready) || ($thread->sandbox_state_changed_at !== null && $ready['at'] < $thread->sandbox_state_changed_at->getTimestamp())) {
            return null;
        }

        return ['port' => (int) $ready['port'], 'at' => (int) $ready['at']];
    }

    private function remember(Thread $thread, string $state, ?string $error = null, ?int $port = null): string
    {
        Cache::put($this->key('state', $thread), $state, self::STATE_TTL_SECONDS);

        if ($port !== null) {
            Cache::put($this->key('ready', $thread), ['port' => $port, 'at' => now()->getTimestamp()], self::STATE_TTL_SECONDS);
        }

        $error === null ? Cache::forget($this->key('error', $thread)) : Cache::put($this->key('error', $thread), SecretRedactor::redact($error), self::STATE_TTL_SECONDS);

        ApiRequests::previewStateChanged($thread, $state);

        return $state;
    }

    private function key(string $name, Thread $thread): string
    {
        return "thread-preview:{$name}:{$thread->id}";
    }
}
