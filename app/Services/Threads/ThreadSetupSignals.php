<?php

namespace App\Services\Threads;

use App\Models\Repository;
use App\Models\Thread;

/**
 * Tells the thread page how far the first setup of a thread got, so it can name the step that runs instead of a queue:
 * a `setup` event with `step` (sandbox, checkout, agent) as each one begins, the branch it works on and `at`, the time
 * to the millisecond. The page reads the time of each step from the events, so the length of the setup survives a
 * reload. A thread that ran before has
 * nothing to set up and sends nothing.
 */
class ThreadSetupSignals
{
    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /** @param  'sandbox'|'checkout'|'agent'  $step */
    public function begin(Thread $thread, string $step, ?string $branch = null): void
    {
        if ($thread->runs()->exists()) {
            return;
        }

        $this->publisher->append($thread->id, 'setup', ['step' => $step, 'branch' => $branch, 'at' => now()->format('Y-m-d\TH:i:s.vP')]);
    }

    /** The checkout of the base branch; a workspace holds files without a remote, so it checks nothing out and has no such step. */
    public function checkout(Thread $thread, Repository $repository): void
    {
        if ($repository->is_workspace) {
            return;
        }

        $this->begin($thread, 'checkout', $thread->branch ?? $repository->default_branch);
    }
}
