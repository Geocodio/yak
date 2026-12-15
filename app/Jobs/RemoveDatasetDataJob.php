<?php

namespace App\Jobs;

use App\Models\Dataset;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetVolumes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes the data sandbox, the snapshots and the volume of a deleted repository's dataset. A volume that a
 * running sandbox still has attached stays, and the job tries again later.
 */
class RemoveDatasetDataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    /** @var list<int> */
    public array $backoff = [60, 300, 600];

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

    public function failed(Throwable $failure): void
    {
        Log::channel('yak')->error('Could not remove the data of a deleted repository; remove the volume by hand when no repository uses it (incus storage volume delete)', ['volume' => $this->volumeName, 'error' => $failure->getMessage()]);
    }
}
