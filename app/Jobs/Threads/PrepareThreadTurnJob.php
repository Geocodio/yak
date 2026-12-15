<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\TaskRun;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Does the slow part of sending a message: wakes the sandbox, prepares the GitHub tokens and sends the turn the
 * request recorded. The action run shows the step the job has reached; a failure leaves the turn pending, so the
 * sweep goes on trying, and the message offers Retry and Edit.
 */
class PrepareThreadTurnJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public const KIND = 'send_message';

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $taskRunId, public readonly int $actionRunId)
    {
        $this->onQueue('yak-claude');
    }

    public function handle(ThreadTurns $turns): void
    {
        $actionRun = ActionRun::query()->find($this->actionRunId);
        $run = TaskRun::query()->find($this->taskRunId);

        if ($actionRun === null) {
            return;
        }

        if ($run === null) {
            $actionRun->succeed();

            return;
        }

        try {
            $turns->prepare($run, fn (string $step) => $actionRun->heartbeat($step));
        } catch (Throwable $exception) {
            report($exception);
            $actionRun->fail('Yak could not start this turn: ' . Str::limit($exception->getMessage(), 200));

            return;
        }

        $actionRun->succeed(['turnState' => $run->refresh()->getAttribute('turn_state')->value]);
    }

    public function failed(Throwable $exception): void
    {
        ActionRun::query()->find($this->actionRunId)?->fail('Yak could not start this turn. Try again.');
    }
}
