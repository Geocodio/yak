<?php

namespace App\Services\Datasets;

use App\Enums\DatasetRefresh;
use App\Exceptions\DatasetCommandFailed;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a thread sandbox or a preview its own copy-on-write clone of the
 * current dataset version and removes it again with the sandbox. A repository
 * without a fetched dataset costs no incus call.
 */
class DatasetClones
{
    public function __construct(
        private readonly DatasetVolumes $volumes,
        private readonly DatasetVersions $versions,
    ) {}

    public function attach(Thread|BranchDeployment $owner, Repository $repository, string $container): ?DatasetClone
    {
        $dataset = Dataset::where('repository_id', $repository->id)->first();

        if ($dataset === null || $dataset->current_version_id === null || ! $this->ownsDataset($owner, $repository) || $dataset->isWithheld()) {
            return null;
        }

        $existing = $this->rowFor($owner);

        if ($existing !== null && $existing->destroyed_at === null) {
            return $existing;
        }

        return $this->giveCopy($owner, $dataset, $dataset->currentVersion()->firstOrFail(), $container, DatasetClone::volumeNameFor($owner));
    }

    /**
     * Brings the data of a stopped sandbox up to date before its start: gives it a copy, swaps an older copy
     * for one of the current version, or takes a copy away that its repository may not hold. The caller holds
     * the lock that nobody starts the sandbox with, and calls this only on a stopped container, which is
     * checked again here before a disk changes. What is already right costs no Incus command. A failure is
     * logged and the sandbox starts as it is, except that a copy which may not be held and cannot be removed
     * throws: the start must fail then.
     *
     * @throws DatasetCommandFailed
     */
    public function refresh(Thread|BranchDeployment $owner, Repository $repository, string $container): DatasetRefresh
    {
        $dataset = Dataset::where('repository_id', $repository->id)->first();
        $row = $this->rowFor($owner);
        $hasCopy = $row !== null && $row->destroyed_at === null;

        if ($dataset === null || ! $this->ownsDataset($owner, $repository)) {
            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }

        $isWithheld = $dataset->isWithheld();

        if ($hasCopy && ! $isWithheld && ($dataset->current_version_id === null || $row->dataset_version_id === $dataset->current_version_id)) {
            return DatasetRefresh::Kept;
        }

        if (! $hasCopy && ($isWithheld || $dataset->current_version_id === null)) {
            return DatasetRefresh::None;
        }

        if ($this->volumes->instanceStatus($container) !== 'STOPPED') {
            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }

        if ($isWithheld) {
            $this->removeCopy($row);

            return DatasetRefresh::None;
        }

        try {
            return $hasCopy ? $this->replace($owner, $row, $dataset, $container) : $this->attachFresh($owner, $dataset, $container);
        } catch (Throwable $failure) {
            $this->logFailure('Dataset refresh failed; the sandbox starts as it is', $owner, $failure);

            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }
    }

    /**
     * Gives a copy that is older than the current data up, or one that may not be held. Only for a stopped container,
     * under the lock of its owner. False when nothing was to be done or the copy stays.
     */
    public function releaseStale(Thread|BranchDeployment $owner): bool
    {
        $row = $this->rowFor($owner);

        if ($row === null || $row->destroyed_at !== null) {
            return false;
        }

        $dataset = $row->version->dataset;

        if (! $dataset->isWithheld() && ($dataset->current_version_id === null || $row->dataset_version_id === $dataset->current_version_id)) {
            return false;
        }

        try {
            if ($this->volumes->instanceStatus($row->container_name) !== 'STOPPED') {
                return false;
            }

            $this->removeCopy($row);

            return true;
        } catch (Throwable $failure) {
            $this->logFailure('Could not release an old dataset copy; the sweep tries again', $owner, $failure);

            return false;
        }
    }

    /**
     * A sub-thread copied from its parent carries the `data` disk of the parent's volume. The disk leaves the
     * child's container before its first start, and the child gets a clone of the version the parent holds. When
     * the clone fails the child starts without data. When the disk cannot leave, this throws: the child must not
     * start with the parent's disk.
     *
     * @throws DatasetCommandFailed
     */
    public function giveOwnCopy(Thread $parent, Thread $child, string $childContainer): void
    {
        $repository = Repository::where('slug', $child->repo)->first();
        $dataset = $repository === null ? null : Dataset::where('repository_id', $repository->id)->first();

        // Without a dataset the parent never had a disk, so no Incus command runs.
        if ($dataset === null) {
            return;
        }

        $this->volumes->detach($childContainer);

        $source = $this->rowFor($parent);

        if ($source === null || $source->destroyed_at !== null || ! $this->ownsDataset($child, $repository) || $dataset->isWithheld()) {
            return;
        }

        $this->giveCopy($child, $dataset, $source->version, $childContainer, DatasetClone::volumeNameFor($child));
    }

    /**
     * After the start of a sandbox that got a new copy: the sandbox user owns the mount folder (the folder only, never
     * the files below), and a mount inside the workspace stays out of git. A failure is logged and never fails the start.
     */
    public function settleStarted(Thread|BranchDeployment $owner, string $container): void
    {
        $row = $this->rowFor($owner);

        if ($row === null || $row->destroyed_at !== null) {
            return;
        }

        $mountPath = rtrim($row->version->dataset->mount_path, '/');

        try {
            $this->volumes->claimMountForSandboxUser($container, $mountPath);

            $workspace = rtrim((string) config('yak.sandbox.workspace_path', '/workspace'), '/');

            if ($owner instanceof Thread && $mountPath !== $workspace && str_starts_with($mountPath, $workspace . '/')) {
                $this->volumes->excludeFromGit($container, $workspace, '/' . $this->escapePattern(substr($mountPath, strlen($workspace) + 1)));
            }
        } catch (Throwable $failure) {
            $this->logFailure('Could not settle the data copy after the start', $owner, $failure);
        }
    }

    public function destroyFor(Thread|BranchDeployment $owner): void
    {
        $clone = $this->rowFor($owner);

        if ($clone === null || $clone->destroyed_at !== null) {
            return;
        }

        try {
            $this->volumes->detach($clone->container_name);
        } catch (DatasetCommandFailed) {
            // The container is already gone, which removed the device with it.
        }

        $this->volumes->deleteVolume($clone->volume_name);
        $clone->update(['destroyed_at' => now()]);
        $this->versions->releaseClone($clone);
    }

    /**
     * Clones the version, attaches the clone and records it. A failure leaves nothing behind and the sandbox
     * without data.
     */
    private function giveCopy(Thread|BranchDeployment $owner, Dataset $dataset, DatasetVersion $version, string $container, string $cloneVolume): ?DatasetClone
    {
        try {
            $this->volumes->clone($dataset->volume_name, $version->version, $cloneVolume);
            $this->volumes->attach($container, $cloneVolume, $dataset->mount_path);

            return DatasetClone::updateOrCreate(
                ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()],
                ['dataset_version_id' => $version->id, 'volume_name' => $cloneVolume, 'container_name' => $container, 'destroyed_at' => null],
            );
        } catch (Throwable $failure) {
            $this->logFailure('Dataset clone failed; the sandbox starts without the dataset', $owner, $failure);
            $this->deleteVolumeQuietly($cloneVolume);

            return null;
        }
    }

    /**
     * A sandbox without a live row. A kill in an earlier run can have left a disk or a volume behind, so both
     * names of the owner's volume are cleared first. The row is written last.
     */
    private function attachFresh(Thread|BranchDeployment $owner, Dataset $dataset, string $container): DatasetRefresh
    {
        $plain = DatasetClone::volumeNameFor($owner);

        $this->volumes->detach($container);
        $this->volumes->deleteVolume($plain);
        $this->volumes->deleteVolume($plain . '-next');

        return $this->giveCopy($owner, $dataset, $dataset->currentVersion()->firstOrFail(), $container, $plain) === null ? DatasetRefresh::None : DatasetRefresh::Attached;
    }

    /**
     * The new clone is made first, under the owner's other volume name. Then the disk is swapped, then the old volume
     * is deleted. A kill or failure after any step leaves the row for the old copy, or for no copy, never for a disk
     * that is not there: the row is written after the disk it names is attached, and a row for an old version
     * is replaced again at the next start, whatever the container holds.
     */
    private function replace(Thread|BranchDeployment $owner, DatasetClone $row, Dataset $dataset, string $container): DatasetRefresh
    {
        $plain = DatasetClone::volumeNameFor($owner);
        $next = $row->volume_name === $plain ? $plain . '-next' : $plain;
        $oldVolume = $row->volume_name;
        $oldVersion = $row->version;
        $newVersion = $dataset->currentVersion()->firstOrFail();

        // A volume of that name is left from a run that was killed: it may still be attached.
        if ($this->volumes->volumeExists($next)) {
            $this->volumes->detach($container);
            $this->volumes->deleteVolume($next);
        }

        try {
            $this->volumes->clone($dataset->volume_name, $newVersion->version, $next);
            $this->volumes->detach($container);
        } catch (Throwable $failure) {
            $this->deleteVolumeQuietly($next);

            throw $failure;
        }

        try {
            $this->volumes->attach($container, $next, $dataset->mount_path);
        } catch (Throwable $failure) {
            // The container has no disk now, and the row says so.
            $this->logFailure('Dataset swap failed; the sandbox starts without the dataset', $owner, $failure);
            $row->update(['destroyed_at' => now()]);
            $this->deleteVolumeQuietly($next);
            $this->finishRelease($oldVolume, $oldVersion);

            return DatasetRefresh::None;
        }

        $row->update(['dataset_version_id' => $newVersion->id, 'volume_name' => $next, 'container_name' => $container, 'destroyed_at' => null]);
        $this->finishRelease($oldVolume, $oldVersion);

        return DatasetRefresh::Replaced;
    }

    /**
     * Takes the disk away, then the row says so, then the volume goes and the snapshot too when no copy uses it.
     * A disk that cannot be detached throws and the row stays.
     */
    private function removeCopy(DatasetClone $row): void
    {
        $this->volumes->detach($row->container_name);
        $row->update(['destroyed_at' => now()]);
        $this->finishRelease($row->volume_name, $row->version);
    }

    /** Best effort: the row is right already. An old snapshot is deleted by the next sweep when this fails. */
    private function finishRelease(string $volume, DatasetVersion $version): void
    {
        try {
            $this->volumes->deleteVolume($volume);
            $this->versions->releaseVersion($version);
        } catch (Throwable $failure) {
            Log::warning('Could not delete an old dataset copy; the sweep tries again', ['volume' => $volume, 'error' => $this->volumes->scrub($failure->getMessage())]);
        }
    }

    private function logFailure(string $message, Thread|BranchDeployment $owner, Throwable $failure): void
    {
        Log::warning($message, [
            'owner' => $owner->getMorphClass() . ':' . $owner->getKey(),
            'error' => $this->volumes->scrub($failure->getMessage()),
        ]);
    }

    /** Escapes the characters that mean something in a gitignore pattern. */
    private function escapePattern(string $path): string
    {
        return (string) preg_replace('/ $/', '\\ ', addcslashes($path, '\\*?[]'));
    }

    private function rowFor(Thread|BranchDeployment $owner): ?DatasetClone
    {
        return DatasetClone::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->first();
    }

    /** A multi-repo thread gets the primary repository's dataset only. */
    private function ownsDataset(Thread|BranchDeployment $owner, Repository $repository): bool
    {
        if ($owner instanceof BranchDeployment) {
            return true;
        }

        $primary = $owner->primaryRepository()->value('repo') ?? $owner->repo;

        return $primary === $repository->slug;
    }

    private function deleteVolumeQuietly(string $volume): void
    {
        try {
            $this->volumes->deleteVolume($volume);
        } catch (Throwable) {
            // Best effort; the sweep reclaims a stranded volume.
        }
    }
}
