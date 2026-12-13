<?php

namespace App\Listeners;

use App\Events\TurnCompleted;
use App\Jobs\Threads\FindOpenQuestionsJob;

/**
 * Queues the check for questions at the end of a completed turn's reply.
 */
class QueueOpenQuestionsCheck
{
    public function handle(TurnCompleted $event): void
    {
        if (config('yak.threads.find_open_questions') && $event->run->thread_id !== null) {
            dispatch(new FindOpenQuestionsJob($event->run->id));
        }
    }
}
