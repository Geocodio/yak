<?php

namespace App\Services\Threads;

use App\Models\Thread;

/**
 * Tells the thread page how far the first setup of a thread got, so it can name the step that runs instead of a queue:
 * a `setup` event with `step` (sandbox, checkout, agent) as each one begins and the branch it works on. The page reads
 * the time of each step from the events, so the length of the setup survives a reload. A thread that ran before has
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

        $this->publisher->append($thread->id, 'setup', ['step' => $step, 'branch' => $branch]);
    }
}
