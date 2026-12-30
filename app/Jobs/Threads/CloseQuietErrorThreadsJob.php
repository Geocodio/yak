<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Closes the error threads that a person closed together, one in each turn of the queue: the same workers prepare
 * everybody's turns, and those must not wait behind hundreds of closes.
 */
class CloseQuietErrorThreadsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = ThreadActionJob::TIMEOUT_SECONDS;

    /**
     * @param  list<int>  $actionRunIds  one pending run for each thread
     */
    public function __construct(public readonly array $actionRunIds)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(): void
    {
        // A run that is silent for too long counts as lost, and its thread would come back in the list.
        ActionRun::query()->whereKey($this->actionRunIds)->where('status', 'pending')->update(['heartbeat_at' => now()]);

        $run = ActionRun::query()->find($this->actionRunIds[0] ?? null);

        if ($run !== null) {
            (new CloseQuietErrorThreadJob($run->id, $run->subject_id, null))->handle();
        }

        $this->goOn();
    }

    /**
     * A close that takes too long ends the worker, but not the closes after it.
     */
    public function failed(?Throwable $exception): void
    {
        ActionRun::query()->find($this->actionRunIds[0] ?? null)?->fail('Yak could not save the work and stop the sandbox. The thread is still open.');

        $this->goOn();
    }

    private function goOn(): void
    {
        $rest = array_slice($this->actionRunIds, 1);

        if ($rest !== []) {
            self::dispatch($rest);
        }
    }
}
