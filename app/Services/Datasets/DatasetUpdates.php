<?php

namespace App\Services\Datasets;

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Exceptions\DatasetCommandFailed;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a dataset current, one small step per call of `advance()`.
 *
 * One call looks at the stored state and does the next thing: starts the download command in a data
 * sandbox, checks on it, or finishes it. The update row keeps what each step learned, so a worker killed
 * between two steps loses nothing:
 *
 * - A row still in `Starting` at the start of a call means the worker died while creating the sandbox.
 *   It ends as failed (normal backoff) and its container is deleted; it is not started again in place.
 * - When the command has exited with 0, the call stores the fingerprint of the files on the row. From
 *   then on nobody asks the unit again and nobody runs the command again: the container may be gone.
 * - Before the container is stopped, the snapshot name is stored on the row. The snapshot is taken under
 *   that name (one that exists already is reused), then the rows change in one transaction.
 * - An update that ends in any other way deletes the snapshot it named unless a version row has the name.
 *   A container or snapshot that cannot be deleted stays named on its ended row, and a later call tries
 *   again, at most every 10 minutes, so a broken Incus does not hold a worker every minute.
 *
 * One lock per dataset surrounds every call, because creating the sandbox deletes a container of the
 * same name. A call that cannot get the lock returns silently. The lock outlives the job's 870 second
 * timeout; the queue kills a job at 900.
 *
 * Time budget of one call, in seconds. Every step after the command has ended checks what is left and
 * waits for the next call when it needs more. Before them: config read 30 (the GitHub client's own
 * limit), state 60, output 60. Then fingerprint 700; for the same data, delete 300 + one old snapshot
 * 120 = 420; otherwise clean stop 150 + delete 300 + snapshot 120 = 570, then deleting old snapshots 120
 * each (a failure there is only logged). The elapsed time counts from the start of the call, so the
 * config read and the first two queries are already spent when a step checks. Starting is not bounded by
 * a sum: delete a leftover 300, create the sandbox
 * (copy 600, limits, volume, device, start, ready check, owner, checkout 600) and write the command
 * can add up to more than 870 when everything is slow. A job killed there leaves a `Starting` row,
 * which the next call ends as failed and cleans up.
 */
class DatasetUpdates
{
    public const SETTINGS_CHANGED = 'The settings changed. Check them again.';

    public const PUBLIC_LOGIN = 'A public repository cannot use a login for its data.';

    public const UNKNOWN_VISIBILITY_LOGIN = 'Yak does not know yet whether this repository is public, so it cannot use data downloaded with a login. Try again after the next repository sync.';

    private const PUBLIC_HAD_LOGIN = 'This repository is public and its data was downloaded with a login, so sandboxes get none of it. Yak keeps the data; make the repository private to use it again.';

    private const STORAGE_UNREADABLE = 'Updates are paused: the storage of this server could not be read.';

    public const NO_VALUE = 'This server has no value for ';

    private const LOCK_SECONDS = 1200;

    private const JOB_SECONDS = 870;

    private const FINGERPRINT_SECONDS = 700;

    private const PUBLISH_SECONDS = 570;

    private const UNCHANGED_SECONDS = 420;

    private const NO_ANSWER_GRACE_MINUTES = 30;

    private const KEEP_UPDATES = 30;

    private const CLEANUP_RETRY_MINUTES = 10;

    private const PAUSE_RETRY_MINUTES = 30;

    private float $deadline = 0.0;

    public function __construct(
        private readonly DatasetSandbox $sandbox,
        private readonly DatasetVolumes $volumes,
        private readonly DatasetVersions $versions,
        private readonly SandboxManager $pool,
        private readonly DatasetNotifier $notifier,
    ) {}

    /**
     * Copies the `data` block of the repository's default branch to its row, and writes the login names
     * every time. Only the default branch is read, whatever a thread has checked out. A request passes the config
     * that Yak read last, so it never waits for GitHub; every update step reads it again.
     */
    public function sync(Repository $repository, ?DatasetConfig $config = null): ?Dataset
    {
        $config ??= DatasetConfig::fromRepository($repository);

        return $config === null ? null : $this->write($repository, $config);
    }

    public function advance(Dataset $dataset): void
    {
        $lock = Cache::lock('yak:dataset-advance:' . $dataset->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $fresh = Dataset::find($dataset->id);

            if ($fresh !== null) {
                $this->deadline = (float) now()->format('U.u') + self::JOB_SECONDS;
                $this->step($fresh);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Approves the logins and size the admin confirmed and makes the dataset due. Under a row lock the row must still
     * hold exactly those values, else nothing is written. Returns the sentence that says why it refused, or null. A
     * public repository, or one whose visibility is unknown, gets no login and keeps no volume that came with one; the
     * unknown case is named, because the hourly visibility sync fills it.
     *
     * @param  list<string>  $confirmedNames
     */
    public function enable(Dataset $dataset, ?User $user, array $confirmedNames, ?int $confirmedSizeGb): ?string
    {
        $refusal = DB::transaction(function () use ($dataset, $user, $confirmedNames, $confirmedSizeGb): ?string {
            $locked = Dataset::query()->with('repository')->lockForUpdate()->findOrFail($dataset->id);
            $names = $locked->secret_names ?? [];
            $sorted = [$names, $confirmedNames];
            sort($sorted[0]);
            sort($sorted[1]);

            if ($sorted[0] !== $sorted[1] || $locked->declared_size_gb !== $confirmedSizeGb) {
                return self::SETTINGS_CHANGED;
            }

            $publicRefusal = self::publicRefusal($locked, $names);

            if ($publicRefusal !== null) {
                return $publicRefusal;
            }

            $locked->update([
                'enabled_at' => $locked->enabled_at ?? now(),
                'enabled_by_user_id' => $user?->id,
                'approved_secret_names' => $confirmedNames,
                'size_cap_gb' => $confirmedSizeGb,
                'next_check_at' => now(),
                'failed_attempts' => 0,
                'pause_reason' => null,
            ]);

            return null;
        });

        if ($refusal === null) {
            AdvanceDatasetJob::dispatch($dataset->id);
        }

        return $refusal;
    }

    /**
     * Why a public repository, or one whose visibility is unknown, may not use this dataset, or null when it may.
     *
     * @param  list<string>  $names
     */
    public static function publicRefusal(Dataset $dataset, array $names): ?string
    {
        return match (true) {
            ! $dataset->hasHadLogin($names) || ! $dataset->repository->isPublicOnGitHub() => null,
            $dataset->repository->github_visibility === null => self::UNKNOWN_VISIBILITY_LOGIN,
            $names !== [] => self::PUBLIC_LOGIN,
            default => self::PUBLIC_HAD_LOGIN,
        };
    }

    /** Turns updates off and keeps the data. The next `advance` ends an active update and deletes its sandbox. */
    public function disable(Dataset $dataset): void
    {
        $dataset->update(['enabled_at' => null, 'enabled_by_user_id' => null, 'approved_secret_names' => null, 'pause_reason' => null]);

        AdvanceDatasetJob::dispatch($dataset->id);
    }

    public function retryNow(Dataset $dataset): void
    {
        $dataset->update(['next_check_at' => now()]);

        AdvanceDatasetJob::dispatch($dataset->id);
    }

    private function step(Dataset $dataset): void
    {
        $repository = $dataset->repository;
        $config = DatasetConfig::fromRepository($repository);
        $dataset = $config === null ? $dataset : $this->write($repository, $config);
        $active = $dataset->activeUpdate();

        $stopReason = $this->stopReason($dataset, $config);

        if ($stopReason !== null || $config === null) {
            if ($active !== null) {
                $this->end($active, DatasetUpdateStatus::Failed, (string) $stopReason);
            }

            $this->removeLeftovers($dataset);

            $pause = in_array($stopReason, [self::PUBLIC_LOGIN, self::PUBLIC_HAD_LOGIN], true) ? $stopReason : null;

            if ($dataset->pause_reason !== $pause) {
                $dataset->update(['pause_reason' => $pause]);
            }

            return;
        }

        $secrets = DatasetSecrets::for($config);

        if ($active !== null) {
            try {
                $secrets = $secrets->alsoRedacting($active->login_values);
            } catch (DecryptException $exception) {
                // Without the values it started with, the output cannot be redacted, so none of it is kept.
                report($exception);
                $this->end($active, DatasetUpdateStatus::Failed, 'The app key changed during the download.', isFailure: true);

                return;
            }

            $this->progress($dataset, $active, $config, $secrets);

            return;
        }

        if (! $this->removeLeftovers($dataset) || (! $this->isDueByTime($dataset) && $dataset->pause_reason === null)) {
            return;
        }

        $reason = $this->refusal($dataset, $config, $secrets);

        if ($dataset->pause_reason !== $reason) {
            $dataset->update(['pause_reason' => $reason]);
        }

        // The admin sees a missing value while they approve. A notice about it would use up the one that the first failure needs.
        if ($reason !== null && $secrets->missing() === [] && $dataset->current_version_id === null && ! $this->isReadFailure($reason)) {
            $this->notifier->problem($dataset->fresh() ?? $dataset, $reason);
        }

        if ($reason === null && $this->isDueByTime($dataset)) {
            $this->start($dataset, $config, $secrets);
        }
    }

    /** Why an update may not run at all, or null. A public repository's threads hold nothing private. */
    private function stopReason(Dataset $dataset, ?DatasetConfig $config): ?string
    {
        return match (true) {
            ! $dataset->isEnabled() => 'Updates were turned off.',
            $config === null => 'The repository no longer declares this data.',
            $dataset->needsApproval($config) => 'The data settings changed and need a new yes.',
            $config->loginNames() !== [] && $dataset->repository->isPublicOnGitHub() => self::PUBLIC_LOGIN,
            $dataset->hasHadLogin(null) && $dataset->repository->isPublicOnGitHub() => self::PUBLIC_HAD_LOGIN,
            default => null,
        };
    }

    private function write(Repository $repository, DatasetConfig $config): Dataset
    {
        $dataset = Dataset::firstOrNew(['repository_id' => $repository->id]);
        $dataset->volume_name ??= Dataset::volumeNameFor($repository);
        $dataset->fill([
            'name' => $config->name,
            'source_prefix' => $config->prefix,
            'version_key' => $config->versionKey,
            'mount_path' => $config->mountPath,
            'declared_size_gb' => $config->sizeGb,
            'command' => $config->command,
            'version_file' => $config->versionFile,
            'secret_names' => $config->loginNames(),
            'check_every_hours' => $config->checkEveryHours,
        ])->save();

        return $dataset;
    }

    private function isDueByTime(Dataset $dataset): bool
    {
        return $dataset->next_check_at === null || $dataset->next_check_at->lte(now());
    }

    /**
     * The sentence that says why nothing starts, or null when it may (a public repository is caught by
     * `stopReason()` before this).
     */
    private function refusal(Dataset $dataset, DatasetConfig $config, DatasetSecrets $secrets): ?string
    {
        return $this->missingSentence($secrets) ?? ($this->poolIsFull() === false ? null : $this->pausedSentence());
    }

    private function missingSentence(DatasetSecrets $secrets): ?string
    {
        $missing = $secrets->missing();

        return $missing === [] ? null : self::NO_VALUE . implode(', ', $missing) . '.';
    }

    /** True above the watermark, null when the pool cannot be read. */
    private function poolIsFull(): ?bool
    {
        try {
            return $this->pool->poolUsedPercent() >= (int) config('yak.threads.pool_watermark_percent');
        } catch (SandboxCommandFailed $failure) {
            Log::channel('yak')->warning('Could not read the storage pool for a dataset update', ['error' => $failure->getMessage()]);

            return null;
        }
    }

    /** A storage read that failed for now is no problem an admin must act on. */
    private function isReadFailure(string $reason): bool
    {
        return $reason === self::STORAGE_UNREADABLE;
    }

    private function pausedSentence(): string
    {
        $free = $this->volumes->poolFreeGigabytes();

        return $free === null ? self::STORAGE_UNREADABLE : "Updates are paused: the server has {$free} GB free.";
    }

    private function start(Dataset $dataset, DatasetConfig $config, DatasetSecrets $secrets): void
    {
        $update = $dataset->updates()->create([
            'status' => DatasetUpdateStatus::Starting,
            'sandbox_name' => $this->sandbox->name($dataset),
            'wanted_versions' => $this->wantedVersions($dataset),
            'started_at' => now(),
        ]);

        if ($dataset->current_version_id === null) {
            $dataset->update(['status' => DatasetStatus::Fetching]);
        }

        if ($config->loginNames() !== [] && $dataset->used_login_at === null) {
            $dataset->update(['used_login_at' => now()]);
        }

        $this->prune($dataset);
        $this->launch($dataset, $update, $config, $secrets);
    }

    /**
     * The values of `version_file` the volume must hold. A dataset without versions per branch holds none.
     *
     * @return list<string>
     */
    private function wantedVersions(Dataset $dataset): array
    {
        return [];
    }

    private function launch(Dataset $dataset, DatasetUpdate $update, DatasetConfig $config, DatasetSecrets $secrets): void
    {
        try {
            $commit = $this->sandbox->create($dataset, $dataset->repository, $config);

            // The login reaches the container only after the same gate that every other step passes, read fresh.
            $fresh = Dataset::with('repository')->find($dataset->id);

            if ($fresh === null) {
                $this->sandbox->remove((string) $update->sandbox_name);

                return;
            }

            // Making the sandbox takes minutes, so somebody may have replaced or removed a login.
            $secrets = DatasetSecrets::for($config);
            $reason = $this->stopReason($fresh, $config) ?? $this->missingSentence($secrets);

            if ($reason !== null) {
                $this->end($update, DatasetUpdateStatus::Failed, $reason);

                return;
            }

            if ($config->isCommand()) {
                $update->update(['login_values' => $secrets->environment()]);
            }

            $this->sandbox->start($dataset, $config, $secrets, $update->wanted_versions ?? []);
            $update->update(['status' => DatasetUpdateStatus::Running, 'commit_sha' => $commit]);
        } catch (Throwable $failure) {
            if (! $failure instanceof DatasetCommandFailed) {
                report($failure);
            }

            $this->end($update, DatasetUpdateStatus::Failed, 'The data sandbox could not be started.', $secrets->redact($failure->getMessage()), isFailure: true);
        }
    }

    private function progress(Dataset $dataset, DatasetUpdate $update, DatasetConfig $config, DatasetSecrets $secrets): void
    {
        if ($update->status === DatasetUpdateStatus::Starting) {
            $this->end($update, DatasetUpdateStatus::Failed, 'The data sandbox could not be started in time.', isFailure: true);

            return;
        }

        if ($update->fingerprint !== null) {
            $this->finish($dataset, $update, $config, $secrets);

            return;
        }

        $name = $update->sandbox_name ?? $this->sandbox->name($dataset);
        $minutes = (int) config('yak.datasets.fetch_timeout_minutes');
        $isOverdue = $update->started_at?->addMinutes($minutes + self::NO_ANSWER_GRACE_MINUTES)->isPast() ?? false;

        try {
            $state = $this->sandbox->state($name);
        } catch (DatasetCommandFailed) {
            if ($isOverdue) {
                $this->end($update, DatasetUpdateStatus::TimedOut, "The command ran longer than {$minutes} minutes.", isFailure: true);
            }

            return;
        }

        if ($state === DatasetUnitState::Running) {
            $this->watch($dataset, $update, $secrets, $isOverdue, $minutes);

            return;
        }

        $tail = $state === DatasetUnitState::Lost ? null : $this->tail($name, $secrets);

        match ($state) {
            DatasetUnitState::Succeeded => $this->finish($dataset, $update, $config, $secrets, $tail),
            DatasetUnitState::Failed => $this->end($update, DatasetUpdateStatus::Failed, 'The command stopped with an error.', $tail, isFailure: true),
            DatasetUnitState::TimedOut => $this->end($update, DatasetUpdateStatus::TimedOut, "The command ran longer than {$minutes} minutes.", $tail, isFailure: true),
            default => $this->end($update, DatasetUpdateStatus::Lost, 'The sandbox stopped before the command ended.', isFailure: true),
        };
    }

    /** A running command: stop it above the watermark or past its limit, else store how far it is. */
    private function watch(Dataset $dataset, DatasetUpdate $update, DatasetSecrets $secrets, bool $isOverdue, int $minutes): void
    {
        $name = $update->sandbox_name ?? $this->sandbox->name($dataset);

        if ($isOverdue) {
            $this->end($update, DatasetUpdateStatus::TimedOut, "The command ran longer than {$minutes} minutes.", $this->tail($name, $secrets), isFailure: true);

            return;
        }

        if ($this->poolIsFull() === true) {
            $sentence = $this->pausedSentence();
            $this->end($update, DatasetUpdateStatus::Failed, $sentence, $this->tail($name, $secrets), pauseReason: $sentence, nextCheckAt: now()->addMinutes(self::PAUSE_RETRY_MINUTES));

            return;
        }

        $update->update([
            'downloaded_bytes' => $this->volumes->usedBytes($dataset->volume_name) ?? $update->downloaded_bytes,
            'output_tail' => $this->tail($name, $secrets) ?? $update->output_tail,
        ]);
    }

    private function finish(Dataset $dataset, DatasetUpdate $update, DatasetConfig $config, DatasetSecrets $secrets, ?string $tail = null): void
    {
        $name = $update->sandbox_name ?? $this->sandbox->name($dataset);

        try {
            if ($update->fingerprint === null) {
                if (! $this->hasTime(self::FINGERPRINT_SECONDS)) {
                    return;
                }

                $fingerprint = $this->sandbox->fingerprint($name);

                if ($fingerprint === null) {
                    $this->end($update, DatasetUpdateStatus::Failed, 'The command finished, but the folder is empty.', $tail, isFailure: true);

                    return;
                }

                $update->update(['fingerprint' => $fingerprint, 'output_tail' => $tail ?: $update->output_tail]);
            }

            $fresh = Dataset::with('repository')->find($dataset->id) ?? $dataset;
            $reason = $this->stopReason($fresh, $config);

            if ($reason !== null) {
                $this->end($update, DatasetUpdateStatus::Failed, $reason);

                return;
            }

            $held = $update->wanted_versions ?? [];
            $current = $fresh->currentVersion;

            if ($current !== null && $this->isSameData($current, (string) $update->fingerprint, $held)) {
                if (! $this->hasTime(self::UNCHANGED_SECONDS)) {
                    return;
                }

                $this->sandbox->remove($name);
                $this->deleteUnusedSnapshot($update);
                $this->succeed($fresh, $update, DatasetUpdateStatus::Unchanged);

                return;
            }

            if (! $this->hasTime(self::PUBLISH_SECONDS)) {
                return;
            }

            if ($update->snapshot_name === null) {
                $update->update(['snapshot_name' => CarbonImmutable::now('UTC')->format('Ymd-His')]);
            }

            $this->sandbox->stop($name);
            $this->sandbox->remove($name);
            $this->versions->publish($fresh, (string) $update->snapshot_name, $held, (string) $update->fingerprint, fn () => $this->succeed($fresh, $update, DatasetUpdateStatus::Changed));
        } catch (DatasetCommandFailed $failure) {
            $this->end($update, DatasetUpdateStatus::Failed, 'The update could not be finished.', $secrets->redact($failure->getMessage()), isFailure: true);
        }
    }

    /**
     * @param  list<string>  $held
     */
    private function isSameData(DatasetVersion $current, string $fingerprint, array $held): bool
    {
        $before = $current->held_versions ?? [];
        sort($before);
        sort($held);

        return $current->fingerprint === $fingerprint && $before === $held;
    }

    /** Writes the rows of a command that ended well. The sandbox is already deleted. */
    private function succeed(Dataset $dataset, DatasetUpdate $update, DatasetUpdateStatus $status): void
    {
        DB::transaction(function () use ($dataset, $update, $status): void {
            $update->update(['status' => $status, 'sandbox_name' => null, 'snapshot_name' => null, 'error' => null, 'login_values' => null, 'finished_at' => now()]);
            $dataset->update([
                'status' => DatasetStatus::Ready,
                'last_error' => null,
                'pause_reason' => null,
                'failed_attempts' => 0,
                'admins_notified_at' => null,
                'checked_at' => now(),
                'next_check_at' => now()->addHours($dataset->check_every_hours),
            ]);
        });
    }

    /**
     * Ends an update that did not succeed, keeps the current data and deletes the sandbox. A failure
     * moves the next check back: 10 minutes, 1 hour, then the regular time. Other endings leave the
     * schedule alone. A sandbox that cannot be deleted keeps `sandbox_name`, so a later call tries again.
     */
    private function end(DatasetUpdate $update, DatasetUpdateStatus $status, string $sentence, ?string $tail = null, bool $isFailure = false, ?string $pauseReason = null, ?CarbonInterface $nextCheckAt = null): void
    {
        $dataset = $update->dataset;
        $attempts = $dataset->failed_attempts + 1;

        DB::transaction(function () use ($update, $dataset, $status, $sentence, $tail, $isFailure, $pauseReason, $attempts, $nextCheckAt): void {
            $update->update(['status' => $status, 'error' => $sentence, 'output_tail' => $tail === '' ? null : $tail, 'login_values' => null, 'finished_at' => now()]);
            $dataset->update([
                'status' => $dataset->current_version_id === null ? ($isFailure ? DatasetStatus::Failed : DatasetStatus::Absent) : DatasetStatus::Ready,
                'pause_reason' => $pauseReason ?? $dataset->pause_reason,
            ] + (! $isFailure ? ($nextCheckAt === null ? [] : ['next_check_at' => $nextCheckAt]) : [
                'last_error' => mb_substr($sentence, 0, 1000),
                'failed_attempts' => $attempts,
                'next_check_at' => match (true) {
                    $attempts === 1 => now()->addMinutes(10),
                    $attempts === 2 => now()->addHour(),
                    default => now()->addHours($dataset->check_every_hours),
                },
            ]));
        });

        $this->removeSandbox($update);
        $this->removeSnapshot($update);

        if ($isFailure) {
            try {
                $this->notifier->problem($dataset->fresh() ?? $dataset);
            } catch (Throwable $failure) {
                Log::channel('yak')->warning('Could not tell the admins about a dataset problem', ['dataset' => $dataset->id, 'error' => $failure->getMessage()]);
            }
        }
    }

    private function removeSandbox(DatasetUpdate $update): void
    {
        try {
            $this->sandbox->remove((string) $update->sandbox_name);
            $update->update(['sandbox_name' => null]);
        } catch (DatasetCommandFailed $failure) {
            $update->touch();
            Log::channel('yak')->warning('Could not delete the data sandbox; a later update step tries again', ['sandbox' => $update->sandbox_name, 'error' => $failure->getMessage()]);
        }
    }

    private function removeSnapshot(DatasetUpdate $update): void
    {
        try {
            $this->deleteUnusedSnapshot($update);
        } catch (DatasetCommandFailed $failure) {
            $update->touch();
            Log::channel('yak')->warning('Could not delete a dataset snapshot; a later update step tries again', ['snapshot' => $update->snapshot_name, 'error' => $failure->getMessage()]);
        }
    }

    /** Deletes the snapshot an update named, unless a version row has that name, and forgets the name. */
    private function deleteUnusedSnapshot(DatasetUpdate $update): void
    {
        if ($update->snapshot_name === null) {
            return;
        }

        $dataset = $update->dataset;

        if (! $dataset->versions()->where('version', $update->snapshot_name)->exists()) {
            $this->volumes->deleteSnapshot($dataset->volume_name, $update->snapshot_name);
        }

        $update->update(['snapshot_name' => null]);
    }

    /**
     * Deletes the containers and snapshots that ended updates still name. Each is tried every 10 minutes
     * at most. A dataset without such a row costs no Incus call. Returns false while a container is
     * still there.
     */
    private function removeLeftovers(Dataset $dataset): bool
    {
        $leftovers = $dataset->updates()
            ->whereNotIn('status', [DatasetUpdateStatus::Starting, DatasetUpdateStatus::Running])
            ->where(fn ($query) => $query->whereNotNull('sandbox_name')->orWhereNotNull('snapshot_name'))
            ->get();

        foreach ($leftovers->filter(fn (DatasetUpdate $update): bool => $update->updated_at?->lte(now()->subMinutes(self::CLEANUP_RETRY_MINUTES)) ?? true) as $update) {
            if ($update->sandbox_name !== null) {
                $this->removeSandbox($update);
            }

            $this->removeSnapshot($update);
        }

        return $dataset->updates()->whereNotIn('status', [DatasetUpdateStatus::Starting, DatasetUpdateStatus::Running])->whereNotNull('sandbox_name')->doesntExist();
    }

    /** Keeps the newest updates; a row that still names a container stays until it is deleted. */
    private function prune(Dataset $dataset): void
    {
        $oldest = $dataset->updates()->latest('id')->skip(self::KEEP_UPDATES)->value('id');

        if ($oldest !== null) {
            $dataset->updates()->where('id', '<=', $oldest)->whereNull('sandbox_name')->whereNull('snapshot_name')->delete();
        }
    }

    private function hasTime(int $seconds): bool
    {
        return (float) now()->format('U.u') + $seconds <= $this->deadline;
    }

    private function tail(string $sandbox, DatasetSecrets $secrets): ?string
    {
        try {
            return $this->sandbox->outputTail($sandbox, $secrets);
        } catch (DatasetCommandFailed) {
            return null;
        }
    }
}
