<?php

namespace App\Services\Threads\Files;

use App\DataTransferObjects\Files\SandboxUnavailable;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadRecovery;

/**
 * The one rule for whether a sandbox can serve files to a person now, and if not, why. A stopped or paused sandbox
 * answers waking at once and its wake is queued; nothing wakes inside the request.
 */
class SandboxFileAvailability
{
    public function __construct(private readonly ThreadAccess $access, private readonly SandboxServers $servers) {}

    /** @throws SandboxServerUnreachable when the sandbox is on a server that does not answer, since no wake can help then */
    public function check(Thread $thread, User $user): ?SandboxUnavailable
    {
        if ($thread->owner_side === ThreadOwnerSide::Device) {
            return new SandboxUnavailable(SandboxUnavailable::ON_DEVICE);
        }

        if ($thread->sandbox_state === ThreadSandboxState::Running) {
            return null;
        }

        // A sandbox in another state is not there yet or not any more, so the silence of its server says nothing about it.
        if (in_array($thread->sandbox_state, [ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true)) {
            $this->servers->assertReachable($thread->sandboxServer());
        }

        $canDrive = $this->access->canDrive($user, $thread);

        if ($thread->isOpen() && ThreadRecovery::isRestoreQueued($thread)) {
            return new SandboxUnavailable(
                SandboxUnavailable::WAKING,
                waitingForSlot: $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox,
                restoring: true,
            );
        }

        switch ($thread->sandbox_state) {
            case ThreadSandboxState::None:
            case ThreadSandboxState::Destroying:
            case ThreadSandboxState::Destroyed:
                if (! $thread->isOpen()) {
                    return new SandboxUnavailable(SandboxUnavailable::CLOSED_DESTROYED);
                }

                if ($thread->sandbox_state === ThreadSandboxState::None && $thread->blocked_reason !== ThreadBlockReason::RestoreFailed) {
                    return new SandboxUnavailable(
                        SandboxUnavailable::DESTROYED,
                        waitingForSlot: $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox,
                        isNotCreated: true,
                        isAboutToBeCreated: $thread->isAboutToGetSandbox(),
                    );
                }

                return new SandboxUnavailable(SandboxUnavailable::DESTROYED, canRestore: $canDrive);
            case ThreadSandboxState::Starting:
                return new SandboxUnavailable(SandboxUnavailable::WAKING, restoring: true);
            default:
                if (! $canDrive) {
                    return new SandboxUnavailable(SandboxUnavailable::ASLEEP);
                }

                WakeThreadSandboxJob::request($thread);

                return new SandboxUnavailable(SandboxUnavailable::WAKING, waitingForSlot: $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox);
        }
    }
}
