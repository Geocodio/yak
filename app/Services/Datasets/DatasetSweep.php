<?php

namespace App\Services\Datasets;

use App\Enums\DatasetVersionStatus;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Self-heals dataset state after a crash: clones whose container is gone are
 * released, stopped sandboxes and sleeping previews give up copies of old data
 * (under the lock that guards their start), and superseded snapshots nobody
 * clones any more are deleted. The pool belongs to one Yak install: every volume
 * in it that matches a clone name is this install's. The sweep never deletes a main
 * data volume; it logs one that no dataset names, and only the removal job of a
 * deleted repository deletes one.
 */
class DatasetSweep
{
    private const MAIN_VOLUME_PATTERN = '/^yak-data-\d+(-[a-z0-9-]+)?$/';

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
                $state = $this->volumes->instanceState($clone->container_name);

                // A row whose owner is gone is released with its container, never before.
                if ($state === DatasetVolumes::GONE) {
                    $this->clones->releaseRow($clone);
                    $reclaimed++;
                } elseif ($owner === null) {
                    if ($state !== null) {
                        Log::warning('A dataset copy whose owner is gone stays while its container lives; it pins its snapshot', ['clone' => $clone->id, 'volume' => $clone->volume_name, 'container' => $clone->container_name]);
                    }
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
     * Clone volumes of an owner, older than an hour, that no live row names. One that is in use stays. A list
     * that cannot be read deletes nothing. A main data volume that no dataset names is only reported, once a day
     * for each volume older than an hour: a restored database or a second install on the pool must never lose hours of download.
     */
    private function deleteLeftOverVolumes(): int
    {
        $volumes = $this->volumes->customVolumes();

        if ($volumes === null) {
            return 0;
        }

        $named = DatasetClone::whereNull('destroyed_at')->pluck('volume_name')->all();
        $mainNames = Dataset::pluck('volume_name')->all();
        $deleted = 0;

        foreach ($volumes as $volume) {
            if (preg_match(self::MAIN_VOLUME_PATTERN, $volume['name']) && ! in_array($volume['name'], $mainNames, true)) {
                // A volume that a deleted repository's removal job may still be working on is young or retried within the hour; an older one is reported once a day.
                if ($volume['created_at']->isBefore(now()->subHour()) && Cache::add('yak:dataset-unnamed-volume:' . $volume['name'], true, now()->addDay())) {
                    Log::warning('A main data volume exists and no dataset names it; remove it by hand when no repository uses it', ['volume' => $volume['name']]);
                }

                continue;
            }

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
}
