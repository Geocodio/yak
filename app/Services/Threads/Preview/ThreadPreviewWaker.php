<?php

namespace App\Services\Threads\Preview;

use App\DataTransferObjects\PreviewApp;
use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\PreviewWakeOutcome;
use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\ThreadSandbox;

/**
 * Brings a thread's sandbox and dev server up for a preview request and holds
 * the request for at most the hold limit. Reads Yak's own sandbox state, never
 * the hypervisor. A visit never waits here; the queued job does the waking. A closed thread, a local machine thread or a destroyed
 * sandbox is never woken or restored by a view.
 */
class ThreadPreviewWaker
{
    public function __construct(
        private ThreadSandbox $sandbox,
        private ThreadPreviewDevServer $devServer,
        private DeploymentContainerManager $containers,
        private ThreadPreviewManifestReader $reader,
        private ThreadPreviewStatus $status,
        private SandboxServers $servers,
    ) {}

    /**
     * Answers a preview visit at once. A preview that is ready is served; anything else queues the wake and
     * reports where it stands from Yak's own state, so the waking page can show its steps and poll.
     *
     * @param  bool  $retryFailure  true when a person asked to try a failed preview again
     * @param  bool  $acceptsExpiredCheck  true for a visit through the proxy, which has a retry page for an app that is
     *                                     down after all: it is served while the queued wake renews the expired health check
     */
    public function requestWake(Thread $thread, bool $retryFailure = false, bool $acceptsExpiredCheck = false): PreviewWakeOutcome
    {
        $thread->refresh();

        $unwakeable = $this->unwakeable($thread);

        if ($unwakeable !== null) {
            return $unwakeable;
        }

        // Its address leads nowhere, and the proxy would wait for it.
        if (! $this->servers->isReachable($thread->sandboxServer())) {
            WakeThreadPreviewJob::dispatch($thread->id, $retryFailure);

            return PreviewWakeOutcome::failing(SandboxServerUnreachable::SENTENCE);
        }

        if ($thread->sandbox_state === ThreadSandboxState::Running && $thread->sandbox_ip !== null && ($port = $this->devServer->readyPort($thread)) !== null) {
            return PreviewWakeOutcome::ready($thread->sandbox_ip, $port);
        }

        $state = $this->status->state($thread);
        $lastReadyPort = $acceptsExpiredCheck && $state === 'ready' && $thread->sandbox_ip !== null ? $this->devServer->lastReadyPort($thread) : null;

        // A failed start stays failed until a person retries it, so a visit does not queue the same failure again.
        if ($state !== 'failing' || $retryFailure) {
            $this->sandbox->markSessionOpen($thread);
            WakeThreadPreviewJob::dispatch($thread->id, $retryFailure);
        }

        if ($lastReadyPort !== null) {
            return PreviewWakeOutcome::ready((string) $thread->sandbox_ip, $lastReadyPort);
        }

        return match ($state) {
            'waiting_for_slot' => PreviewWakeOutcome::waitingForSlot(['Waking the sandbox']),
            'failing', 'invalid_manifest' => PreviewWakeOutcome::failing($this->devServer->error($thread) ?? 'The dev server did not start.'),
            'no_manifest' => PreviewWakeOutcome::noManifest(),
            'starting_dev_server' => PreviewWakeOutcome::waking(['Waking the sandbox', 'Starting the dev server']),
            default => PreviewWakeOutcome::waking(['Waking the sandbox']),
        };
    }

    /**
     * The wake itself, for the queued job: wakes the sandbox and starts the dev server, and reports how far it got.
     *
     * @param  bool  $retryFailure  true when a person asked to try a failed preview again
     */
    public function wake(Thread $thread, bool $retryFailure = false): PreviewWakeOutcome
    {
        $thread->refresh();

        $unwakeable = $this->unwakeable($thread);

        if ($unwakeable !== null) {
            return $unwakeable;
        }

        if ($thread->sandbox_state === ThreadSandboxState::Running && ($port = $this->devServer->readyPort($thread)) !== null) {
            return $this->ready($thread, $port, []);
        }

        // The sandbox runs from the first step of its build on. Before the checkout and the setup are done the dev server would run the wrong code.
        if ($thread->isSandboxBeingBuilt()) {
            return PreviewWakeOutcome::waking(['Waking the sandbox']);
        }

        $steps = [];

        if ($thread->sandbox_state !== ThreadSandboxState::Running) {
            $steps[] = 'Waking the sandbox';
            $wake = $this->sandbox->ensureAwake($thread);

            if ($wake->waitingForSlot) {
                return PreviewWakeOutcome::waitingForSlot($steps);
            }

            if (! $wake->ready && ! $wake->restoring) {
                return PreviewWakeOutcome::failing('The sandbox could not be woken.', $steps);
            }

            if ($thread->refresh()->sandbox_state !== ThreadSandboxState::Running) {
                return PreviewWakeOutcome::waking($steps);
            }
        }

        $steps[] = 'Starting the dev server';
        $state = $this->devServer->ensureStarted($thread, $retryFailure);

        return match ($state) {
            'ready' => ($port = $this->devServer->readyPort($thread)) === null ? PreviewWakeOutcome::waking($steps) : $this->ready($thread, $port, $steps),
            'no_manifest' => PreviewWakeOutcome::noManifest(),
            'invalid_manifest', 'failing' => PreviewWakeOutcome::failing($this->devServer->error($thread) ?? 'The dev server did not start.', $steps),
            default => PreviewWakeOutcome::waking($steps),
        };
    }

    private function unwakeable(Thread $thread): ?PreviewWakeOutcome
    {
        if (! $thread->isOpen()) {
            return PreviewWakeOutcome::closed();
        }

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            return PreviewWakeOutcome::localMachine();
        }

        if (in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true)) {
            return PreviewWakeOutcome::destroyed();
        }

        return null;
    }

    /** Whether the cached manifest declares the app; null when no manifest is cached yet. */
    public function isAppDeclared(Thread $thread, ?string $app): ?bool
    {
        $manifest = $this->devServer->cachedManifest($thread);

        return $manifest === null ? null : ($app === null || $manifest->appForHostSuffix($app) !== null);
    }

    /**
     * The port an app's dev server listens on, or null when the manifest does
     * not declare the app. Reads the cached manifest and falls back to the
     * sandbox once.
     */
    public function portForApp(Thread $thread, ?string $app): ?int
    {
        $manifest = $this->manifestFor($thread);
        $declared = $app === null ? $manifest?->app(null) : $manifest?->appForHostSuffix($app);

        return $declared === null ? null : $manifest->portFor($declared);
    }

    /** The declared app for a name (null is the default app), or null when the manifest does not declare it. */
    public function appFor(Thread $thread, ?string $app): ?PreviewApp
    {
        $manifest = $this->manifestFor($thread);

        return $app !== null && $manifest?->hasDeclaredApps() !== true ? null : $manifest?->app($app);
    }

    private function manifestFor(Thread $thread): ?PreviewManifest
    {
        $manifest = $this->devServer->cachedManifest($thread);

        if ($manifest === null) {
            $manifest = $this->reader->read($thread)->manifest;

            if ($manifest !== null) {
                $this->devServer->cacheManifest($thread, $manifest);
            }
        }

        return $manifest;
    }

    /** @param list<string> $steps */
    private function ready(Thread $thread, int $port, array $steps): PreviewWakeOutcome
    {
        $address = $thread->sandbox_ip ?? $this->containers->resolveContainerIp((string) SandboxReference::of($thread));

        if ($thread->sandbox_ip === null) {
            $thread->forceFill(['sandbox_ip' => $address])->saveQuietly();
        }

        return PreviewWakeOutcome::ready($address, $port, $steps);
    }
}
