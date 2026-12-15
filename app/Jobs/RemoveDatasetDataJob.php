<?php

namespace App\Jobs;

use App\Models\Dataset;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetVolumes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Removes the data sandbox, the snapshots and the volume of a deleted repository's dataset. A volume that a
 * running sandbox still has attached stays, and the job tries again later.
 */
class RemoveDatasetDataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    /**
     * @param  list<string>  $snapshotNames
     */
    public function __construct(public readonly string $volumeName, public readonly array $snapshotNames)
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(DatasetVolumes $volumes, DatasetSandbox $sandbox): void
    {
        $sandbox->remove($sandbox->name(new Dataset(['volume_name' => $this->volumeName])));

        foreach ($this->snapshotNames as $snapshotName) {
            $volumes->deleteSnapshot($this->volumeName, $snapshotName);
        }

        if (! $volumes->deleteVolumeUnlessInUse($this->volumeName)) {
            $this->release(600);
        }
    }
}
