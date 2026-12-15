<?php

namespace App\Jobs;

use App\Models\Dataset;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes the next step of one dataset's update. The `yak-deployments` worker kills a job after 900
 * seconds and its command line allows 3 tries, so the job has one try and stops itself at 870.
 */
class AdvanceDatasetJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 870;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $datasetId)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->datasetId;
    }

    public function handle(DatasetUpdates $updates): void
    {
        $dataset = Dataset::find($this->datasetId);

        if ($dataset !== null) {
            $updates->advance($dataset);
        }
    }
}
