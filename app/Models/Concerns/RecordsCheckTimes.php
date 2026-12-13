<?php

namespace App\Models\Concerns;

/**
 * Keeps `ci_started_at` and `ci_finished_at` true to `ci_status`, wherever the state is saved. The plan board draws
 * the checks from them.
 */
trait RecordsCheckTimes
{
    protected static function bootRecordsCheckTimes(): void
    {
        static::saving(function (self $row): void {
            if (! $row->isDirty('ci_status')) {
                return;
            }

            if ($row->ci_status === 'running') {
                $row->forceFill(['ci_started_at' => now(), 'ci_finished_at' => null]);
            } elseif (in_array($row->ci_status, ['passing', 'failing'], true) && $row->ci_started_at !== null) {
                $row->forceFill(['ci_finished_at' => now()]);
            }
        });
    }
}
