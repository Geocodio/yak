<?php

namespace App\Services\Datasets;

use App\Enums\DatasetVersionStatus;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Self-heals dataset state after a crash: clones whose container is gone are
 * released, stopped sandboxes and sleeping previews give up copies of old data
 * (under the lock that guards their start), and superseded snapshots nobody
 * clones any more are deleted. The pool belongs to one Yak install: every volume
 * in it that matches a clone name is this install's.
 */
class DatasetSweep
{
    public function __construct(
        private readonly DatasetVolumes $volumes,
        private readonly DatasetVersions $versions,
        private readonly DatasetClones $clones,
        private readonly ThreadSandbox $threads,
        private readonly DeploymentContainerManager $previews,
    ) {}

    /** Returns how many clones and snapshots were reclaimed. */
    public function run(): int
    {
        $reclaimed = 0;

        DatasetClone::whereNull('destroyed_at')->with('owner')->get()->each(function (DatasetClone $clone) use (&$reclaimed): void {
            try {
                $owner = $clone->owner;

                if ($owner === null || $this->containerIsGone($clone->container_name)) {
                    $this->clones->releaseRow($clone);
                    $reclaimed++;
                } elseif ($owner instanceof Thread ? $this->threads->releaseStaleData($owner) : $this->previews->releaseStaleData($owner)) {
                    $reclaimed++;
                }
            } catch (Throwable $failure) {
                Log::warning('The dataset sweep could not release a copy; it goes on', ['clone' => $clone->id, 'error' => $this->volumes->scrub($failure->getMessage())]);
            }
        });

        $reclaimed += $this->deleteLeftOverVolumes();

        DatasetVersion::where('status', DatasetVersionStatus::Ready)->with('dataset')->get()->each(function (DatasetVersion $version) use (&$reclaimed): void {
            if ($version->id === $version->dataset->current_version_id) {
                return;
            }

            $this->versions->retireSuperseded($version->dataset);

            if ($version->fresh()?->status === DatasetVersionStatus::Retired) {
                $reclaimed++;
            }
        });

        return $reclaimed;
    }

    /**
     * Volumes with the exact name of an owner's clone, older than an hour, that no live row names. One that is
     * in use stays. A list that cannot be read deletes nothing.
     */
    private function deleteLeftOverVolumes(): int
    {
        $volumes = $this->volumes->customVolumes();

        if ($volumes === null) {
            return 0;
        }

        $named = DatasetClone::whereNull('destroyed_at')->pluck('volume_name')->all();
        $deleted = 0;

        foreach ($volumes as $volume) {
            if (! preg_match(DatasetClone::VOLUME_NAME_PATTERN, $volume['name']) || in_array($volume['name'], $named, true) || $volume['created_at']->isAfter(now()->subHour())) {
                continue;
            }

            try {
                $deleted += $this->volumes->deleteVolumeUnlessInUse($volume['name']) ? 1 : 0;
            } catch (Throwable $failure) {
                Log::warning('The dataset sweep could not delete a left-over volume', ['volume' => $volume['name'], 'error' => $this->volumes->scrub($failure->getMessage())]);
            }
        }

        return $deleted;
    }

    /** A container is gone only on the measured "not found" answer; any other failure is unclear and leaves the copy alone. */
    private function containerIsGone(string $container): bool
    {
        $result = Process::timeout(30)->run(['incus', 'info', $container]);

        return ! $result->successful()
            && str_contains($result->errorOutput(), 'Failed to fetch instance')
            && str_contains($result->errorOutput(), 'Instance not found');
    }
}
