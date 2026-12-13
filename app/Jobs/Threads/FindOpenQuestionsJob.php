<?php

namespace App\Jobs\Threads;

use App\Models\TaskRun;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks for questions at the end of the reply of a completed turn. A failure only means no card.
 */
class FindOpenQuestionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $runId) {}

    public function handle(ThreadOpenQuestions $questions): void
    {
        $run = TaskRun::query()->find($this->runId);

        if ($run !== null) {
            $questions->refresh($run);
        }
    }
}
