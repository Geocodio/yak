<?php

namespace App\Listeners;

use App\Events\ThreadDiffUpdated;
use App\Services\Threads\Notes\NoteAnchors;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * Moves the notes of a thread with the lines they point at once a fresh diff is stored. A failure is reported and
 * never fails the capture.
 */
class RefreshNoteAnchors implements ShouldQueue
{
    public string $queue = 'default';

    public function __construct(private readonly NoteAnchors $anchors) {}

    /**
     * A thread that never had a note queues nothing.
     */
    public function shouldQueue(ThreadDiffUpdated $event): bool
    {
        return $event->thread->last_note_number > 0;
    }

    public function handle(ThreadDiffUpdated $event): void
    {
        try {
            $this->anchors->refresh($event->thread);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
