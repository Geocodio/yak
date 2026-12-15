<?php

namespace App\Jobs\Repositories;

use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The work of a repository action a person started from a settings page. The request created the
 * {@see ActionRun} and answered; this job does the outside calls, reports each step with `heartbeat()` and
 * ends the run. A {@see RepositoryActionRefused} message reaches the page as the failure reason; any other
 * exception is reported and shown as a generic failure.
 */
abstract class RepositoryActionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $actionRunId)
    {
        $this->onQueue('yak-interactive');
    }

    /**
     * @return array<string, mixed> The result the page shows when the run is done.
     *
     * @throws RepositoryActionRefused with the reason shown to the person when the action cannot finish.
     */
    abstract protected function perform(ActionRun $run, Repository $repository): array;

    public function handle(): void
    {
        $run = ActionRun::query()->find($this->actionRunId);
        $repository = $run?->subject;

        if ($run === null || $run->status !== 'pending' || ! $repository instanceof Repository) {
            return;
        }

        try {
            $run->succeed($this->perform($run, $repository));
        } catch (RepositoryActionRefused $exception) {
            $run->fail($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $run->fail('Something went wrong on our side. Try again.');
        }
    }

    public function failed(Throwable $exception): void
    {
        ActionRun::query()->find($this->actionRunId)?->fail('Yak could not finish this in time. Try again.');
    }
}
