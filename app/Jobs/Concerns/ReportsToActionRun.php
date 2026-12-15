<?php

namespace App\Jobs\Concerns;

use App\Models\ActionRun;
use Throwable;

/**
 * A settings job reports to one {@see ActionRun}: it heartbeats the step it is on and ends the run, and a
 * crash that escapes the job's own handling still ends the run instead of leaving it pending. The job has a
 * promoted `actionRunId` constructor property.
 */
trait ReportsToActionRun
{
    protected function run(): ?ActionRun
    {
        return $this->actionRunId === null ? null : ActionRun::query()->find($this->actionRunId);
    }

    /**
     * The run while it is pending. A job whose run already ended (a stale run a person retried, a cancelled run)
     * does nothing, so two jobs never work on the same request.
     */
    protected function pendingRun(): ?ActionRun
    {
        $run = $this->run();

        return $run?->status === 'pending' ? $run : null;
    }

    public function failed(?Throwable $exception): void
    {
        $this->run()?->fail('Something went wrong on our side. Try again.');
    }
}
