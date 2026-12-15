<?php

namespace App\Console\Commands;

use App\Enums\DatasetUpdateStatus;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('yak:dataset-updates')]
#[Description('Queue the next step for each dataset that is due, has an update running, or still has a data sandbox to delete')]
class DatasetUpdatesCommand extends Command
{
    /**
     * One query finds every dataset that needs a step: an enabled one that is due or paused, and any
     * with an update that has not ended or a container that is not deleted yet (a disabled one too).
     */
    public function handle(): int
    {
        $ids = Dataset::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $enabled) => $enabled->whereNotNull('enabled_at')->where(fn (Builder $due) => $due
                    ->whereNull('next_check_at')->orWhere('next_check_at', '<=', now())->orWhereNotNull('pause_reason')))
                ->orWhereHas('updates', fn (Builder $updates) => $updates->whereIn('status', [DatasetUpdateStatus::Starting, DatasetUpdateStatus::Running])
                    ->orWhere(fn (Builder $ended) => $ended->where(fn (Builder $named) => $named->whereNotNull('sandbox_name')->orWhereNotNull('snapshot_name'))->where('updated_at', '<=', now()->subMinutes(10)))))
            ->pluck('id');

        foreach ($ids as $id) {
            AdvanceDatasetJob::dispatch((int) $id);
        }

        $this->info("Queued {$ids->count()} dataset(s).");

        return self::SUCCESS;
    }
}
