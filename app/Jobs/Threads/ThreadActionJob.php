<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The work behind a button on the thread page. The request starts an {@see ActionRun} and queues a subclass;
 * the subclass reports its steps with `$run->heartbeat()` and ends with `$run->succeed()`. A refusal or any
 * other failure ends the run as failed with the reason the page shows next to Retry.
 */
abstract class ThreadActionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public const TIMEOUT_SECONDS = 600;

    public int $timeout = self::TIMEOUT_SECONDS;

    /** Set by a job that queued itself again to wait: its run stays pending. */
    protected bool $isWaiting = false;

    public function __construct(public readonly int $actionRunId)
    {
        $this->onQueue('yak-interactive');
    }

    /**
     * Does the work; a refusal is thrown as {@see ThreadActionRefused}.
     */
    abstract protected function perform(ActionRun $run): void;

    /**
     * What the person reads when something unexpected goes wrong.
     */
    abstract protected function failureMessage(): string;

    public function handle(): void
    {
        $run = ActionRun::query()->find($this->actionRunId);

        if ($run === null || $run->status !== 'pending') {
            return;
        }

        try {
            $this->perform($run);
        } catch (ThreadActionRefused $refused) {
            if ($run->refresh()->status === 'pending') {
                $run->forceFill(['result' => ['reason' => $refused->errorCode]])->save();
                $run->fail($refused->getMessage());
            }

            return;
        } catch (Throwable $exception) {
            report($exception);
            $run->refresh()->status === 'pending' && $run->fail($this->failureMessage());

            return;
        }

        if (! $this->isWaiting && $run->refresh()->status === 'pending') {
            $run->succeed();
        }
    }
}
