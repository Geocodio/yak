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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a dataset current, one small step per call of `advance()`.
 *
 * One call looks at the stored state and does the next thing: starts the download command in a data
 * sandbox, checks on it, or finishes it. Every step can be repeated, and a worker killed between two
 * steps leaves a state that the next call reads correctly:
 *
 * - A row in `Starting` is started again, which deletes the container of the same name first.
 * - A finished command whose container is gone ends as `Lost`; the retry runs the command again (it
 *   ends at once, the files are there) and sees the files against the last published version.
 * - A container that could not be deleted keeps `sandbox_name` on its ended row until a later call
 *   deletes it, so no container stays behind and idle datasets cost no Incus call.
 *
 * When the command exits with 0: fingerprint, compare, stop (clean, so the files are on disk),
 * delete the sandbox, snapshot, then the rows in one transaction. The fingerprint is stored only with
 * the published version.
 *
 * One lock per dataset surrounds every call, because creating the sandbox deletes a container of the
 * same name. A call that cannot get the lock returns silently. The lock outlives the job's 870
 * second timeout; the job queue kills a job at 900.
 *
 * Time budget of one call, in seconds (the timeouts of the Incus commands add up to more than the job
 * allows when everything is slow, so each step checks what is left and the next call continues):
 * config read 30, delete a leftover container 300, create sandbox (copy 600, volume, start, checkout)
 * until it ends or the job is killed, state 60, output 60, fingerprint 480, clean stop 150, delete 300,
 * snapshot 120, delete old snapshots 120 each. Fingerprint needs 480 left, stop to snapshot 570.
 */
class DatasetUpdates
{
    private const LOCK_SECONDS = 1200;

    private const JOB_SECONDS = 870;

    private const FINGERPRINT_SECONDS = 480;

    private const PUBLISH_SECONDS = 570;

    private const NO_ANSWER_GRACE_MINUTES = 30;

    private const KEEP_UPDATES = 30;

    private float $deadline = 0.0;

    public function __construct(
        private readonly DatasetSandbox $sandbox,
        private readonly DatasetVolumes $volumes,
        private readonly DatasetVersions $versions,
        private readonly SandboxManager $pool,
    ) {}

    /**
     * Copies the `data` block of the repository's default branch to its row, and writes the login names
     * every time. Only the default branch is read, whatever a thread has checked out.
     */
    public function sync(Repository $repository): ?Dataset
    {
        $config = DatasetConfig::fromRepository($repository);

        return $config === null ? null : $this->write($repository, $config);
    }

    public function isDue(Dataset $dataset): bool
    {
        $config = DatasetConfig::fromRepository($dataset->repository);

        return $config !== null && ! $dataset->needsApproval($config) && $dataset->activeUpdate() === null && $this->isDueByTime($dataset);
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
                $this->deadline = microtime(true) + self::JOB_SECONDS;
                $this->step($fresh);
            }
        } finally {
            $lock->release();
        }
    }

    /** Approves what the row asks for now (logins and size) and makes the dataset due. Only changes rows. */
    public function enable(Dataset $dataset, ?User $user): void
    {
        $dataset->update([
            'enabled_at' => $dataset->enabled_at ?? now(),
            'enabled_by_user_id' => $user?->id,
            'approved_secret_names' => $dataset->secret_names ?? [],
            'size_cap_gb' => $dataset->declared_size_gb,
            'next_check_at' => now(),
            'failed_attempts' => 0,
            'pause_reason' => null,
        ]);

        AdvanceDatasetJob::dispatch($dataset->id);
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

        $stopReason = match (true) {
            ! $dataset->isEnabled() => 'Updates were turned off.',
            $config === null => 'The repository no longer declares this data.',
            $dataset->needsApproval($config) => 'The data settings changed and need a new yes.',
            default => null,
        };

        if ($stopReason !== null || $config === null) {
            if ($active !== null) {
                $this->end($active, DatasetUpdateStatus::Failed, (string) $stopReason);
            }

            $this->removeLeftovers($dataset);

            if ($dataset->pause_reason !== null) {
                $dataset->update(['pause_reason' => null]);
            }

            return;
        }

        $secrets = DatasetSecrets::for($config);

        if ($active !== null) {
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

        if ($reason === null && $this->isDueByTime($dataset)) {
            $this->start($dataset, $config, $secrets);
        }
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
     * The sentence that says why nothing starts, or null when it may. A public repository's threads hold
     * nothing private, so its data cannot use a login.
     */
    private function refusal(Dataset $dataset, DatasetConfig $config, DatasetSecrets $secrets): ?string
    {
        if ($dataset->repository->isPublicOnGitHub() && $config->loginNames() !== []) {
            return 'A public repository cannot use a login for its data.';
        }

        $missing = $secrets->missing();

        if ($missing !== []) {
            return 'This server has no value for ' . implode(', ', $missing) . '.';
        }

        return $this->poolIsFull() === false ? null : $this->pausedSentence();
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

    private function pausedSentence(): string
    {
        $free = $this->volumes->poolFreeGigabytes();

        return $free === null ? 'Updates are paused: the storage of this server could not be read.' : "Updates are paused: the server has {$free} GB free.";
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
            $commit = $this->sandbox->create($dataset, $dataset->repository);
            $this->sandbox->start($dataset, $config, $update->wanted_versions ?? []);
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
            $this->launch($dataset, $update, $config, $secrets);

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
            DatasetUnitState::Succeeded => $this->finish($dataset, $update, $config, $secrets),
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
            $this->end($update, DatasetUpdateStatus::Failed, $sentence, $this->tail($name, $secrets), pauseReason: $sentence);

            return;
        }

        $update->update([
            'downloaded_bytes' => $this->volumes->usedBytes($dataset->volume_name) ?? $update->downloaded_bytes,
            'output_tail' => $this->tail($name, $secrets) ?? $update->output_tail,
        ]);
    }

    private function finish(Dataset $dataset, DatasetUpdate $update, DatasetConfig $config, DatasetSecrets $secrets): void
    {
        $name = $update->sandbox_name ?? $this->sandbox->name($dataset);

        if (! $this->hasTime(self::FINGERPRINT_SECONDS)) {
            return;
        }

        try {
            $fingerprint = $this->sandbox->fingerprint($name);

            if ($fingerprint === null) {
                $this->end($update, DatasetUpdateStatus::Failed, 'The command finished, but the folder is empty.', $this->tail($name, $secrets), isFailure: true);

                return;
            }

            $held = $update->wanted_versions ?? [];
            $current = $dataset->currentVersion;

            if ($current !== null && $this->isSameData($current, $fingerprint, $held)) {
                $this->sandbox->remove($name);
                $this->succeed($dataset, $update, DatasetUpdateStatus::Unchanged);

                return;
            }

            if (! $this->hasTime(self::PUBLISH_SECONDS)) {
                return;
            }

            $this->sandbox->stop($name);
            $this->sandbox->remove($name);
            $this->versions->publish($dataset, $held, $fingerprint, fn () => $this->succeed($dataset, $update, DatasetUpdateStatus::Changed));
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
            $update->update(['status' => $status, 'sandbox_name' => null, 'error' => null, 'finished_at' => now()]);
            $dataset->update([
                'status' => DatasetStatus::Ready,
                'last_error' => null,
                'pause_reason' => null,
                'failed_attempts' => 0,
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
    private function end(DatasetUpdate $update, DatasetUpdateStatus $status, string $sentence, ?string $tail = null, bool $isFailure = false, ?string $pauseReason = null): void
    {
        $dataset = $update->dataset;
        $attempts = $dataset->failed_attempts + 1;

        DB::transaction(function () use ($update, $dataset, $status, $sentence, $tail, $isFailure, $pauseReason, $attempts): void {
            $update->update(['status' => $status, 'error' => $sentence, 'output_tail' => $tail === '' ? null : $tail, 'finished_at' => now()]);
            $dataset->update([
                'status' => $dataset->current_version_id === null ? ($isFailure ? DatasetStatus::Failed : DatasetStatus::Absent) : DatasetStatus::Ready,
                'pause_reason' => $pauseReason ?? $dataset->pause_reason,
            ] + (! $isFailure ? [] : [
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
    }

    private function removeSandbox(DatasetUpdate $update): void
    {
        try {
            $this->sandbox->remove((string) $update->sandbox_name);
            $update->update(['sandbox_name' => null]);
        } catch (DatasetCommandFailed $failure) {
            Log::channel('yak')->warning('Could not delete the data sandbox; a later update step tries again', ['sandbox' => $update->sandbox_name, 'error' => $failure->getMessage()]);
        }
    }

    /**
     * Deletes the container of ended updates that could not delete it. A dataset without such a row
     * costs no Incus call. Returns false while a container is still there.
     */
    private function removeLeftovers(Dataset $dataset): bool
    {
        $leftovers = $dataset->updates()->whereNotNull('sandbox_name')->whereNotIn('status', [DatasetUpdateStatus::Starting, DatasetUpdateStatus::Running])->get();

        foreach ($leftovers as $update) {
            $this->removeSandbox($update);
        }

        return $leftovers->every(fn (DatasetUpdate $update): bool => $update->sandbox_name === null);
    }

    /** Keeps the newest updates; a row that still names a container stays until it is deleted. */
    private function prune(Dataset $dataset): void
    {
        $oldest = $dataset->updates()->latest('id')->skip(self::KEEP_UPDATES)->value('id');

        if ($oldest !== null) {
            $dataset->updates()->where('id', '<=', $oldest)->whereNull('sandbox_name')->delete();
        }
    }

    private function hasTime(int $seconds): bool
    {
        return microtime(true) + $seconds <= $this->deadline;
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
