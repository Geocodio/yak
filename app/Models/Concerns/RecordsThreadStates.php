<?php

namespace App\Models\Concerns;

use App\Jobs\RecordThreadStatesJob;

/**
 * For models whose changes feed a thread's state. Saving one queues a pass of RecordThreadStatesJob for its family.
 * A model names the thread it belongs to and, when only some columns matter, which ones.
 */
trait RecordsThreadStates
{
    protected static function bootRecordsThreadStates(): void
    {
        static::saved(function (self $model): void {
            if ($model->changesThreadStates()) {
                // Queueing a pass is never a reason for the save itself to fail.
                rescue(fn () => $model->dispatchThreadStatePasses());
            }
        });
    }

    protected function dispatchThreadStatePasses(): void
    {
        RecordThreadStatesJob::dispatchFor($this->threadIdForStates());
    }

    protected function threadIdForStates(): ?int
    {
        return $this->thread_id;
    }

    /**
     * The columns whose change moves a thread's state; empty means any column.
     *
     * @return list<string>
     */
    protected function threadStateColumns(): array
    {
        return [];
    }

    protected function changesThreadStates(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged($this->threadStateColumns());
    }
}
