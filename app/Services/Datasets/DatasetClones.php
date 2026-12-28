<?php

namespace App\Services\Datasets;

use App\DataTransferObjects\SandboxReference;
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
    /**
     * A data step starts no slow command that would end after this many seconds, the clean-up deletes included:
     * after the deadline they are skipped and the sweep deletes those volumes. Only the quick commands after the last
     * slow one (detach and attach, 30 s each) are not checked, so a step ends within 300 + 60 = 360 s.
     */
    public const DATA_STEP_SECONDS = 300;

    /** The limit of a slow Incus command (clone, delete, snapshot). */
    private const SLOW_SECONDS = 120;

    /** The time the running data step must end by, as a timestamp. */
    private ?int $deadline = null;

    /** @var array<string, true> owner and mount path pairs whose refusal is logged already */
    private array $loggedRefusedPaths = [];

    public function __construct(
        private readonly DatasetVolumes $volumes,
        private readonly DatasetVersions $versions,
    ) {}

    /**
     * For a NEW container (a restore or a new preview): it has no `data` disk. A live row of an earlier container
     * is closed first, because the new container never holds the copy it names; then its volumes are deleted and
     * the container gets a fresh clone. Volumes that cannot be deleted are left to the sweep.
     */
    public function attach(Thread|BranchDeployment $owner, Repository $repository, string $container): ?DatasetClone
    {
        if ($this->runsWithoutData($owner)) {
            return null;
        }

        $ownsDeadline = $this->deadline === null;
        $this->deadline ??= now()->getTimestamp() + self::DATA_STEP_SECONDS;

        try {
            return $this->attachWithinDeadline($owner, $repository, $container);
        } finally {
            if ($ownsDeadline) {
                $this->deadline = null;
            }
        }
    }

    private function attachWithinDeadline(Thread|BranchDeployment $owner, Repository $repository, string $container): ?DatasetClone
    {
        $dataset = Dataset::where('repository_id', $repository->id)->first();

        if ($dataset === null || $dataset->current_version_id === null || ! $this->ownsDataset($owner, $repository) || ! $this->mayHoldData($owner, $repository, $dataset) || ! $this->hasAllowedPath($owner, $dataset->mount_path)) {
            return null;
        }

        $existing = $this->rowFor($owner);

        if ($existing !== null && $existing->destroyed_at === null) {
            $existing->update(['destroyed_at' => now()]);

            try {
                $this->detachQuietly($existing->container_name);
                $this->volumes->detach($container);
                $this->deleteBothNames($owner);
            } catch (Throwable $failure) {
                $this->logFailure('Could not delete the old dataset copy; the sweep deletes it and the sandbox starts without the dataset', $owner, $failure);

                return null;
            }

            $this->versions->releaseVersion($existing->version);
        }

        return $this->giveCopy($owner, $dataset, $dataset->currentVersion()->firstOrFail(), $container, DatasetClone::volumeNameFor($owner));
    }

    /**
     * Brings the data of a stopped sandbox up to date before its start: gives it a copy, swaps an older copy
     * for one of the current version, or takes a copy away that its repository may not hold or whose mount path no
     * longer passes the rule. The caller holds the lock that nobody starts the sandbox with. The status is read here before a disk changes. A live
     * current copy and a repository without data cost no Incus command. A failure is logged and the sandbox
     * starts as it is, except that a copy which may not be held and cannot be removed throws: the start must
     * fail then. With `$mayChangeData` false only that removal happens.
     *
     * @throws DatasetCommandFailed
     */
    public function refresh(Thread|BranchDeployment $owner, Repository $repository, string $container, bool $mayChangeData = true, ?int $deadline = null): DatasetRefresh
    {
        if ($this->runsWithoutData($owner)) {
            return DatasetRefresh::None;
        }

        $this->deadline = $deadline ?? now()->getTimestamp() + self::DATA_STEP_SECONDS;

        try {
            return $this->refreshWithinDeadline($owner, $repository, $container, $mayChangeData);
        } finally {
            $this->deadline = null;
        }
    }

    private function refreshWithinDeadline(Thread|BranchDeployment $owner, Repository $repository, string $container, bool $mayChangeData): DatasetRefresh
    {
        $dataset = Dataset::where('repository_id', $repository->id)->first();
        $row = $this->rowFor($owner);
        $hasCopy = $row !== null && $row->destroyed_at === null;

        if ($dataset === null || ! $this->ownsDataset($owner, $repository)) {
            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }

        $mustGo = ! $this->mayHoldData($owner, $repository, $dataset) || ($hasCopy && ! $this->hasAllowedPath($owner, $row->mount_path ?? $dataset->mount_path));

        if (! $hasCopy && ! $mustGo && $dataset->current_version_id === null) {
            return DatasetRefresh::None;
        }

        if ($hasCopy && ! $mustGo && (! $mayChangeData || $this->copyIsCurrent($row, $dataset, $container))) {
            return DatasetRefresh::Kept;
        }

        if (! $mustGo && ! $mayChangeData) {
            return DatasetRefresh::None;
        }

        $status = $this->volumes->instanceStatus($container);

        if ($mustGo && ! in_array($status, ['STOPPED', 'RUNNING', 'FROZEN'], true)) {
            throw DatasetCommandFailed::for('check container status', 0, "The state of {$container} is not known, so a copy that may not be held is not removed.");
        }

        if ($status !== 'STOPPED') {
            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }

        if ($mustGo) {
            $hasCopy ? $this->removeCopy($row) : $this->volumes->detach($container);

            return DatasetRefresh::None;
        }

        if (! $this->hasAllowedPath($owner, $dataset->mount_path)) {
            return $hasCopy ? DatasetRefresh::Kept : DatasetRefresh::None;
        }

        try {
            if ($hasCopy && $row->container_name !== $container) {
                return $this->attach($owner, $repository, $container) === null ? DatasetRefresh::None : DatasetRefresh::Replaced;
            }

            return $hasCopy ? $this->replace($owner, $row, $dataset, $container) : $this->attachFresh($owner, $dataset, $container);
        } catch (Throwable $failure) {
            $this->logFailure('Dataset refresh failed; the sandbox starts as it is', $owner, $failure);

            return $this->hasLiveCopy($owner) ? DatasetRefresh::Kept : DatasetRefresh::None;
        }
    }

    /**
     * Whether the sandbox may hold the dataset at all. A limited thread and a preview of a public repository (or
     * one whose visibility is unknown) get no data, and neither does any sandbox of a withheld dataset.
     */
    public function mayHoldData(Thread|BranchDeployment $owner, Repository $repository, Dataset $dataset): bool
    {
        return ! $this->isLimitedOwner($owner, $repository) && ! $dataset->isWithheld();
    }

    /**
     * Datasets live on the main server only, so a sandbox on another server never has a data disk. The container
     * name would find nothing here, or the container of the same name on the main server.
     */
    private function runsWithoutData(Thread|BranchDeployment $owner): bool
    {
        return $owner instanceof Thread && $owner->sandboxServer() !== SandboxReference::LOCAL;
    }

    private function isLimitedOwner(Thread|BranchDeployment $owner, Repository $repository): bool
    {
        return $owner instanceof Thread
            ? $owner->hasPublicRepoLimits()
            : ($repository->fresh() ?? $repository)->isPublicOnGitHub();
    }

    /**
     * Gives a copy up that is older than the current data, or one that may not be held. Only for a stopped container,
     * under the lock of its owner. False when nothing was to be done or the copy stays.
     */
    public function releaseStale(Thread|BranchDeployment $owner): bool
    {
        $row = $this->rowFor($owner);

        if ($row === null || $row->destroyed_at !== null) {
            return false;
        }

        $dataset = $row->version->dataset;

        if ($this->mayHoldData($owner, $dataset->repository, $dataset) && $this->copyIsCurrent($row, $dataset, $row->container_name)) {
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
     * Why the live copy of the owner may not stay, the withheld reason first. Empty when it may stay.
     *
     * @return list<string>
     */
    public function reasonsCopyMayNotStay(Thread|BranchDeployment $owner): array
    {
        $row = $this->rowFor($owner);

        if ($row === null || $row->destroyed_at !== null) {
            return [];
        }

        $dataset = $row->version->dataset;

        return array_values(array_filter([
            $this->isLimitedOwner($owner, $dataset->repository) ? 'the sandbox of a public repository gets no data' : null,
            $dataset->isWithheld() ? 'the repository is public and its data was downloaded with a login' : null,
            DatasetConfig::isAllowedMountPath($row->mount_path ?? $dataset->mount_path) ? null : 'its mount path is no longer allowed',
        ]));
    }

    /** Whether the container runs now. */
    public function isRunning(string $container): bool
    {
        return $this->volumes->instanceStatus($container) === 'RUNNING';
    }

    /** Whether the container is known to be stopped. False when its status cannot be read. */
    public function isStopped(string $container): bool
    {
        return $this->volumes->instanceStatus($container) === 'STOPPED';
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
        if ($this->runsWithoutData($child)) {
            return;
        }

        $this->volumes->detach($childContainer);

        $repository = Repository::where('slug', $child->repo)->first();
        $dataset = $repository === null ? null : Dataset::where('repository_id', $repository->id)->first();
        $source = $this->rowFor($parent);

        if ($dataset === null || $source === null || $source->destroyed_at !== null || ! $this->ownsDataset($child, $repository) || ! $this->mayHoldData($child, $repository, $dataset) || ! $this->hasAllowedPath($child, $dataset->mount_path)) {
            return;
        }

        $volume = DatasetClone::volumeNameFor($child);
        $this->deleteVolumeQuietly($volume);

        $this->giveCopy($child, $dataset, $source->version, $childContainer, $volume);
    }

    /**
     * After a start: the sandbox user owns the mount folder (the folder only, never the files below), and a mount
     * inside the workspace stays out of git. Runs after every start until it worked once; a failure is logged and
     * never fails the start. A path that no longer passes the rule is never touched.
     */
    public function settleStarted(Thread|BranchDeployment $owner, string $container): bool
    {
        if ($this->runsWithoutData($owner)) {
            return false;
        }

        $row = $this->rowFor($owner);

        if ($row === null || $row->destroyed_at !== null || $row->settled_at !== null) {
            return $row !== null && $row->destroyed_at === null;
        }

        $mountPath = $row->mount_path ?? $row->version->dataset->mount_path;

        if (! $this->hasAllowedPath($owner, $mountPath)) {
            return false;
        }

        try {
            $this->volumes->claimMountForSandboxUser($container, $mountPath);

            $workspace = rtrim((string) config('yak.sandbox.workspace_path', '/workspace'), '/');

            if ($owner instanceof Thread && $mountPath !== $workspace && str_starts_with($mountPath, $workspace . '/')) {
                $this->volumes->excludeFromGit($container, $workspace, '/' . $this->escapePattern(substr($mountPath, strlen($workspace) + 1)));
            }

            $row->update(['settled_at' => now()]);

            return true;
        } catch (Throwable $failure) {
            $this->logFailure('Could not settle the data copy after the start', $owner, $failure);

            return false;
        }
    }

    public function destroyFor(Thread|BranchDeployment $owner): void
    {
        $clone = $this->rowFor($owner);

        if ($clone === null || $clone->destroyed_at !== null) {
            return;
        }

        $this->releaseRow($clone);
    }

    /** The container is gone or going: the device left with it. Both volume names of the owner are deleted. */
    public function releaseRow(DatasetClone $clone): void
    {
        try {
            $this->volumes->detach($clone->container_name);
        } catch (DatasetCommandFailed) {
            // The container is already gone, which removed the device with it.
        }

        $owner = $clone->owner;

        $owner === null ? $this->volumes->deleteVolume($clone->volume_name) : $this->deleteBothNames($owner);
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
            $this->mustHaveTime(self::SLOW_SECONDS);
            $this->volumes->clone($dataset->volume_name, $version->version, $cloneVolume);
            $this->volumes->attach($container, $cloneVolume, $dataset->mount_path);

            return $this->record($owner, $dataset, $version, $cloneVolume, $container);
        } catch (Throwable $failure) {
            $this->logFailure('Dataset clone failed; the sandbox starts without the dataset', $owner, $failure);
            $this->deleteVolumeQuietly($cloneVolume);

            return null;
        }
    }

    /** The row names the disk that is attached now. A new copy has still to be settled after the start. */
    private function record(Thread|BranchDeployment $owner, Dataset $dataset, DatasetVersion $version, string $volume, string $container): DatasetClone
    {
        return DatasetClone::updateOrCreate(
            ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()],
            ['dataset_version_id' => $version->id, 'volume_name' => $volume, 'container_name' => $container, 'mount_path' => $dataset->mount_path, 'settled_at' => null, 'destroyed_at' => null],
        );
    }

    /**
     * A sandbox without a live row. A kill in an earlier run can have left a disk or a volume behind, so the disk
     * and both names of the owner's volume are cleared first. The row is written last.
     */
    private function attachFresh(Thread|BranchDeployment $owner, Dataset $dataset, string $container): DatasetRefresh
    {
        $this->volumes->detach($container);

        if (! $dataset->current_version_id) {
            return DatasetRefresh::None;
        }

        $this->deleteBothNames($owner);

        return $this->giveCopy($owner, $dataset, $dataset->currentVersion()->firstOrFail(), $container, DatasetClone::volumeNameFor($owner)) === null ? DatasetRefresh::None : DatasetRefresh::Attached;
    }

    /**
     * The new clone is made first, under the owner's other volume name. Then the disk is swapped, then the old volume
     * is deleted. The row is written after the disk it names is attached, and every disk change comes before the row
     * change that follows it, so a stop at any step leaves a row for the old copy that is replaced again at the next
     * start, or a row that says there is no copy.
     */
    private function replace(Thread|BranchDeployment $owner, DatasetClone $row, Dataset $dataset, string $container): DatasetRefresh
    {
        $plain = DatasetClone::volumeNameFor($owner);
        $next = $row->volume_name === $plain ? $plain . DatasetClone::NEXT_SUFFIX : $plain;
        $oldVolume = $row->volume_name;
        $oldVersion = $row->version;
        $newVersion = $dataset->currentVersion()->firstOrFail();

        $this->mustHaveTime(self::SLOW_SECONDS);

        // A volume of that name is left from a run that stopped. When it is in use it is the disk of this container.
        if (! $this->volumes->deleteVolumeUnlessInUse($next)) {
            $this->volumes->detach($container);
            $row->update(['destroyed_at' => now()]);
            $this->mustHaveTime(self::SLOW_SECONDS);
            $this->volumes->deleteVolume($next);
        }

        try {
            $this->mustHaveTime(self::SLOW_SECONDS);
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

        $this->record($owner, $dataset, $newVersion, $next, $container);
        $this->finishRelease($oldVolume, $oldVersion);

        return DatasetRefresh::Replaced;
    }

    /**
     * Takes the disk away, then the row says so, then the volumes go and the snapshot too when no copy uses it.
     * A disk that cannot be detached throws and the row stays.
     */
    private function removeCopy(DatasetClone $row): void
    {
        $this->volumes->detach($row->container_name);
        $row->update(['destroyed_at' => now()]);
        $this->finishRelease($row->volume_name, $row->version, $row->owner);
    }

    /** Best effort: the row is right already. The sweep deletes what is left. */
    private function finishRelease(string $volume, DatasetVersion $version, Thread|BranchDeployment|null $owner = null): void
    {
        try {
            if ($owner === null) {
                $this->mustHaveTime(self::SLOW_SECONDS);
                $this->volumes->deleteVolume($volume);
            } else {
                $this->deleteBothNames($owner);
            }

            $this->mustHaveTime(self::SLOW_SECONDS);
            $this->versions->releaseVersion($version);
        } catch (Throwable $failure) {
            Log::warning('Could not delete an old dataset copy; the sweep tries again', ['volume' => $volume, 'error' => $this->volumes->scrub($failure->getMessage())]);
        }
    }

    private function deleteBothNames(Thread|BranchDeployment $owner): void
    {
        $plain = DatasetClone::volumeNameFor($owner);

        $this->mustHaveTime(self::SLOW_SECONDS);
        $this->volumes->deleteVolume($plain);
        $this->mustHaveTime(self::SLOW_SECONDS);
        $this->volumes->deleteVolume($plain . DatasetClone::NEXT_SUFFIX);
    }

    /** The version is the current one (or the dataset has none yet), the mount path is the one that was attached and the row names this container. */
    private function copyIsCurrent(DatasetClone $row, Dataset $dataset, string $container): bool
    {
        return $row->container_name === $container
            && ($dataset->current_version_id === null || $row->dataset_version_id === $dataset->current_version_id)
            && ($row->mount_path === null || $row->mount_path === $dataset->mount_path);
    }

    /** A mount path that no longer passes the rule gets no copy and no change inside the sandbox; the reason is logged once per owner. */
    private function hasAllowedPath(Thread|BranchDeployment $owner, string $mountPath): bool
    {
        if (DatasetConfig::isAllowedMountPath($mountPath)) {
            return true;
        }

        $key = $owner->getMorphClass() . ':' . $owner->getKey() . ':' . $mountPath;

        if (isset($this->loggedRefusedPaths[$key])) {
            return false;
        }

        $this->loggedRefusedPaths[$key] = true;
        Log::warning('The mount path of a dataset is not allowed; the sandbox gets no dataset there', ['owner' => $owner->getMorphClass() . ':' . $owner->getKey(), 'mount_path' => $mountPath]);

        return false;
    }

    private function detachQuietly(string $container): void
    {
        try {
            $this->volumes->detach($container);
        } catch (DatasetCommandFailed) {
            // The container is gone or has no such disk; deleting the volume tells whether it is still in use.
        }
    }

    /** Whether a slow command of `$seconds` still fits before the deadline of the data step. Without a deadline it always does. */
    private function hasTime(int $seconds): bool
    {
        return $this->deadline === null || now()->getTimestamp() + $seconds <= $this->deadline;
    }

    /** @throws DatasetCommandFailed */
    private function mustHaveTime(int $seconds): void
    {
        if (! $this->hasTime($seconds)) {
            throw DatasetCommandFailed::for('data step deadline', 0, 'The data step ran out of time; the next start tries again.');
        }
    }

    private function hasLiveCopy(Thread|BranchDeployment $owner): bool
    {
        $row = $this->rowFor($owner);

        return $row !== null && $row->destroyed_at === null;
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

    /** Skipped once the deadline has passed. */
    private function deleteVolumeQuietly(string $volume): void
    {
        if (! $this->hasTime(self::SLOW_SECONDS)) {
            return;
        }

        try {
            $this->volumes->deleteVolume($volume);
        } catch (Throwable) {
            // Best effort; the sweep reclaims a stranded volume.
        }
    }
}
