<?php

namespace App\Services\Threads;

use App\Jobs\RecordThreadStatesJob;
use App\Models\Thread;
use App\Services\Stacks\ChildCardPublisher;

/**
 * The to-do list of a thread: the steps its agent says it works through. A new list replaces the old one.
 */
class ThreadSteps
{
    public const int LIMIT = 30;

    public function __construct(private readonly ChildCardPublisher $cards) {}

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function replace(Thread $thread, array $steps): void
    {
        $clean = [];

        foreach ($steps as $step) {
            $title = trim((string) ($step['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            $clean[] = ['title' => mb_substr($title, 0, 160), 'state' => in_array($step['state'] ?? null, ['active', 'done'], true) ? $step['state'] : 'pending'];
        }

        $clean = array_slice($clean, 0, self::LIMIT);

        if (($thread->steps ?? []) === $clean) {
            return;
        }

        $thread->forceFill(['steps' => $clean === [] ? null : $clean])->saveQuietly();
        ThreadPageRevision::bump($thread->id);
        // The board of the main thread shows the steps of its sub-threads.
        $this->cards->publish($thread);
        // The row of the thread names the step it is at.
        RecordThreadStatesJob::dispatchFor($thread->id);
    }
}
