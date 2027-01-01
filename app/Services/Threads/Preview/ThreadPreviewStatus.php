<?php

namespace App\Services\Threads\Preview;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxServers;

/**
 * Describes where a thread's preview stands without waking or starting
 * anything: it only reads Yak's own state and the cached dev server state.
 */
class ThreadPreviewStatus
{
    public function __construct(
        private ThreadPreviewDevServer $devServer,
        private ThreadPreviewHosts $hosts,
        private SandboxServers $servers,
    ) {}

    /**
     * @return array{state: 'ready'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'closed'|'local_machine'|'waiting_for_slot', steps: list<string>, log: list<string>, error: ?string, url: ?string}
     */
    public function for(Thread $thread): array
    {
        $thread->refresh();

        $state = $this->state($thread);

        // Whatever the dev server said last, nobody can open it now.
        if (in_array($state, ['ready', 'waking_sandbox', 'starting_dev_server', 'failing', 'waiting_for_slot'], true) && ! $this->servers->isReachable($thread->sandboxServer())) {
            return ['state' => 'failing', 'steps' => [], 'log' => [], 'error' => SandboxServerUnreachable::SENTENCE, 'url' => null];
        }

        return [
            'state' => $state,
            'steps' => match ($state) {
                'waking_sandbox', 'waiting_for_slot' => ['Waking the sandbox'],
                'starting_dev_server' => ['Waking the sandbox', 'Starting the dev server'],
                default => [],
            },
            'log' => $state === 'failing' || $state === 'starting_dev_server' ? $this->devServer->logTail($thread) : [],
            'error' => in_array($state, ['failing', 'invalid_manifest'], true) ? $this->devServer->error($thread) : null,
            'url' => $state === 'ready' ? $this->hosts->urlFor($thread) : null,
        ];
    }

    /**
     * The state from the thread's loaded columns and the cached dev server state, without reloading the thread.
     * A caller that read the dev server states in one batch passes this thread's.
     *
     * @return 'ready'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'closed'|'local_machine'|'waiting_for_slot'
     */
    public function state(Thread $thread, ?string $devServerState = null): string
    {
        if (! $thread->isOpen()) {
            return 'closed';
        }

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            return 'local_machine';
        }

        return match ($thread->sandbox_state) {
            ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed => 'destroyed',
            ThreadSandboxState::Running => match ($devServerState ?? $this->devServer->state($thread)) {
                'ready' => 'ready',
                'failing' => 'failing',
                'no_manifest' => 'no_manifest',
                'invalid_manifest' => 'invalid_manifest',
                default => 'starting_dev_server',
            },
            default => $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox ? 'waiting_for_slot' : 'waking_sandbox',
        };
    }

    /**
     * The state as the web shows it. A thread that has no sandbox yet reads as `destroyed` for the installed apps and
     * for a restore, which treat both alike; the web tells a sandbox that is still to come from one that was removed.
     *
     * @param  'ready'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'closed'|'local_machine'|'waiting_for_slot'  $state
     * @return 'ready'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'
     */
    public function webState(Thread $thread, string $state): string
    {
        if ($state !== 'destroyed' || $thread->sandbox_state !== ThreadSandboxState::None) {
            return $state;
        }

        return match ($thread->blocked_reason) {
            ThreadBlockReason::RestoreFailed => 'create_failed',
            ThreadBlockReason::WaitingForSandbox => 'waiting_for_slot',
            default => $thread->isAboutToGetSandbox() ? 'not_created' : 'not_started',
        };
    }
}
