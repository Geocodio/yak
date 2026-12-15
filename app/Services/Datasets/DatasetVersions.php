<?php

namespace App\Services\Datasets;

use App\Enums\DatasetStatus;
use App\Enums\DatasetVersionStatus;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Publishes updated data as a new version, one snapshot per version, and keeps
 * only the snapshots that the current version or a live clone needs.
 */
class DatasetVersions
{
    public function __construct(private readonly DatasetVolumes $volumes) {}

    /**
     * Snapshots the volume under the given name (a UTC time, `Ymd-His`, chosen and stored by the caller
     * before the first step) and makes the snapshot current. The snapshot is
     * the only Incus call; the rows change together in one transaction. A snapshot of that name that an
     * earlier run took without writing rows is reused. The caller stopped the sandbox first, so the
     * files are on disk.
     *
     * @param  list<string>  $heldVersions  the wanted versions the volume holds
     * @param  Closure(DatasetVersion): void|null  $inTransaction  more rows that must change with the version
     */
    public function publish(Dataset $dataset, string $name, array $heldVersions, string $fingerprint, ?Closure $inTransaction = null): DatasetVersion
    {
        if ($dataset->versions()->where('version', $name)->exists()) {
            throw DatasetCommandFailed::for('snapshot', 0, "A version named {$name} exists already.");
        }

        $this->volumes->snapshot($dataset->volume_name, $name, mayExist: true);

        $version = DB::transaction(function () use ($dataset, $name, $heldVersions, $fingerprint, $inTransaction): DatasetVersion {
            $version = $dataset->versions()->create([
                'version' => $name,
                'status' => DatasetVersionStatus::Ready,
                'fetched_at' => now(),
                'held_versions' => $heldVersions,
                'fingerprint' => $fingerprint,
            ]);
            $dataset->update([
                'status' => DatasetStatus::Ready,
                'current_version_id' => $version->id,
                'last_fetched_at' => now(),
                'last_error' => null,
            ]);
            $inTransaction?->__invoke($version);

            return $version;
        });

        try {
            $this->retireSuperseded($dataset);
        } catch (DatasetCommandFailed $failure) {
            Log::channel('yak')->warning('Could not delete an old dataset snapshot; the sweep tries again', ['error' => $failure->getMessage()]);
        }

        return $version;
    }

    public function retireSuperseded(Dataset $dataset): void
    {
        $dataset->versions()
            ->where('status', DatasetVersionStatus::Ready)
            ->where('id', '!=', $dataset->current_version_id)
            ->get()
            ->each(fn (DatasetVersion $old) => $this->retireWhenUnused($old));
    }

    public function releaseClone(DatasetClone $clone): void
    {
        $this->releaseVersion($clone->version);
    }

    /** Deletes the snapshot of an old version when no copy uses it any more. */
    public function releaseVersion(DatasetVersion $version): void
    {
        if ($version->status === DatasetVersionStatus::Ready && $version->id !== $version->dataset->current_version_id) {
            $this->retireWhenUnused($version);
        }
    }

    private function retireWhenUnused(DatasetVersion $version): void
    {
        if ($version->status !== DatasetVersionStatus::Ready || $version->liveClones()->exists()) {
            return;
        }

        $this->volumes->deleteSnapshot($version->dataset->volume_name, $version->version);
        $version->update(['status' => DatasetVersionStatus::Retired, 'retired_at' => now()]);
    }
}
