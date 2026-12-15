<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\TaskRun;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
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

    /**
     * Each turn has its own run, so a stopped turn's job never reports for the message sent after it.
     */
    public static function kindFor(int $turnId): string
    {
        return self::KIND . ':' . $turnId;
    }

    /** What a person reads when the job fails on a step. */
    private const FAILURES = [
        ThreadTurns::STEP_SANDBOX => 'Yak could not wake the sandbox for this thread.',
        ThreadTurns::STEP_GITHUB => 'Yak could not prepare GitHub access for this thread. The GitHub App may have lost access to the repository.',
        ThreadTurns::STEP_TURN => 'Yak could not start the turn.',
    ];

    public int $tries = 1;

    public const TIMEOUT_SECONDS = 900;

    public int $timeout = self::TIMEOUT_SECONDS;

    public function __construct(public readonly int $taskRunId, public readonly int $actionRunId)
    {
        $this->onQueue('yak-interactive');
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

        $step = ThreadTurns::STEP_SANDBOX;

        try {
            $turns->prepare($run, function (string $reached) use (&$step, $actionRun): void {
                $step = $reached;
                $actionRun->heartbeat($reached);
            });
        } catch (Throwable $exception) {
            // The exception text stays in the log: it can name hosts, paths or tokens every viewer of the thread would see.
            report($exception);
            $actionRun->fail(self::FAILURES[$step] ?? self::FAILURES[ThreadTurns::STEP_TURN]);

            return;
        }

        $actionRun->succeed(['turnState' => $run->refresh()->getAttribute('turn_state')->value]);
    }

    public function failed(Throwable $exception): void
    {
        ActionRun::query()->find($this->actionRunId)?->fail('Yak could not start this turn. Try again.');
    }
}
