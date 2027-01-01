<?php

namespace App\Services\Ssh;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PushRightNotTaken;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ShellNotReady;
use App\Jobs\StartQueuedRequestsAfterWakeJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Process\Exceptions\ProcessTimedOutException;

/**
 * Wakes the sandbox behind a wake listener. It only resumes or starts an existing sandbox; a destroyed one is never
 * restored from a connection, because that rebuild belongs to the person using the thread page.
 */
class SshWake
{
    public function __construct(
        private ThreadSandbox $sandbox,
        private SandboxAuthorizedKeys $authorizedKeys,
        private SandboxServers $servers,
        private DeploymentContainerManager $containers,
    ) {}

    public function handle(Thread $thread): SshWakeResult
    {
        if (! $thread->isOpen()) {
            return new SshWakeResult('closed', message: 'This thread is closed.');
        }

        if (in_array($thread->sandbox_state, [ThreadSandboxState::Destroyed, ThreadSandboxState::Destroying], true)) {
            return new SshWakeResult('destroyed', message: 'This sandbox was destroyed. Restore it from the thread page.');
        }

        if ($thread->sandbox_state === ThreadSandboxState::None
            || $thread->owner_side !== ThreadOwnerSide::Yak
            || $thread->blocked_reason === ThreadBlockReason::RestoreFailed) {
            return new SshWakeResult('no_sandbox');
        }

        WakeThreadSandboxJob::request($thread);
        $thread->refresh();

        if (WakeThreadSandboxJob::takeRefusal($thread) !== null) {
            return new SshWakeResult(PushRightNotTaken::CODE, message: PushRightNotTaken::SENTENCE);
        }

        if (! $this->servers->isReachable($thread->sandboxServer())) {
            return new SshWakeResult(SandboxServerUnreachable::CODE, message: SandboxServerUnreachable::SENTENCE);
        }

        if (! WakeThreadSandboxJob::isAwake($thread)) {
            return new SshWakeResult('waiting', message: $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox ? 'Waiting for a free sandbox.' : 'The sandbox is starting.');
        }

        try {
            $shellUserIds = $this->authorizedKeys->sync($thread);
        } catch (ShellNotReady) {
            return new SshWakeResult('waiting', message: ShellNotReady::SENTENCE . '.');
        }

        try {
            $address = $this->address($thread);
        } catch (DeploymentStartTimeoutException|ProcessTimedOutException) {
            return new SshWakeResult('waiting', message: 'The sandbox is starting.');
        }

        $this->sandbox->markSessionOpen($thread);
        StartQueuedRequestsAfterWakeJob::dispatch($thread->id);

        return new SshWakeResult('ready', $thread->sandbox_container, address: $address, shellUserIds: $shellUserIds);
    }

    /**
     * Where the proxy finds the sandbox. A thread that shares the sandbox of its parent has no address of its own that
     * follows a restart. On the main server null is fine, since the proxy asks Incus there; it cannot ask a runner.
     */
    private function address(Thread $thread): ?string
    {
        $holder = $thread->sharesParentSandbox()
            ? (Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id) ?? $thread)
            : $thread;
        $reference = SandboxReference::of($holder);

        if ($holder->sandbox_ip === null && ! $reference->isLocal()) {
            $holder->forceFill(['sandbox_ip' => $this->containers->resolveContainerIp((string) $reference)])->saveQuietly();
        }

        return $holder->sandbox_ip;
    }
}
