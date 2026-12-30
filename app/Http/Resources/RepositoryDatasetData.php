<?php

namespace App\Http\Resources;

use App\Models\Dataset;
use App\Models\DatasetLogin;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetUpdates;

/**
 * A repository's dataset as its settings page shows it, from the stored config and rows only, so the page never waits
 * for GitHub. Mirrored by `RepositoryDataset` in `resources/js/types/datasets.ts`.
 */
final class RepositoryDatasetData
{
    /**
     * @return array{
     *     state: 'none'|'removed'|'blocked'|'approval'|'changed'|'off'|'updating'|'missing_login'|'paused'|'failed'|'queued'|'ready',
     *     name: ?string,
     *     mountPath: ?string,
     *     command: ?string,
     *     prefix: ?string,
     *     loginNames: list<string>,
     *     logins: list<array{name: string, state: 'saved'|'server'|'missing', isNew: bool}>,
     *     missingSettings: list<string>,
     *     droppedLogins: list<string>,
     *     sizeGb: ?int,
     *     approvedSizeGb?: ?int,
     *     checkEveryHours: int,
     *     reason: ?string,
     *     dataAt: ?string,
     *     checkedAt: ?string,
     *     nextCheckAt: ?string,
     *     failedAttempts: int,
     *     startedAt: ?string,
     *     downloadedBytes: ?int,
     *     output: ?string,
     * }
     */
    public static function for(Repository $repository, ?User $viewer): array
    {
        $config = DatasetConfig::fromStorage($repository);
        $dataset = self::datasetOf($repository, $config);
        $secrets = $config === null ? null : DatasetSecrets::for($config);
        $missing = $secrets?->missing() ?? [];
        $state = self::state($dataset, $config, $missing);
        $update = $dataset->exists ? $dataset->updates()->latest('id')->first() : null;
        $names = $config?->loginNames() ?? [];
        $approved = $dataset->isEnabled() ? $dataset->approved_secret_names ?? [] : null;
        $saved = DatasetLogin::query()->whereIn('name', $names)->pluck('name')->all();

        $data = [
            'state' => $state,
            'name' => $config === null ? $dataset->name : $config->name,
            'mountPath' => $config?->mountPath,
            'command' => $config?->command,
            'prefix' => $config?->prefix,
            'loginNames' => $names,
            'logins' => $config?->isCommand() !== true ? [] : array_map(fn (string $name): array => [
                'name' => $name,
                'state' => match (true) {
                    in_array($name, $missing, true) => 'missing',
                    in_array($name, $saved, true) => 'saved',
                    default => 'server',
                },
                'isNew' => $approved !== null && ! in_array($name, $approved, true),
            ], $names),
            'missingSettings' => $config?->isCommand() === false ? $missing : [],
            'droppedLogins' => array_values(array_diff($approved ?? [], $names)),
            'sizeGb' => $config?->sizeGb,
            'checkEveryHours' => $config === null ? $dataset->check_every_hours : $config->checkEveryHours,
            'reason' => match ($state) {
                'blocked' => DatasetUpdates::publicRefusal($dataset, $names),
                'paused' => $dataset->pause_reason,
                'failed' => $dataset->last_error,
                default => null,
            },
            'dataAt' => $dataset->currentVersion?->fetched_at?->toIso8601String(),
            'checkedAt' => $dataset->checked_at?->toIso8601String(),
            'nextCheckAt' => $dataset->next_check_at?->toIso8601String(),
            'failedAttempts' => $dataset->failed_attempts,
            'startedAt' => $state === 'updating' ? $update?->started_at?->toIso8601String() : null,
            'downloadedBytes' => $state === 'updating' ? $update?->downloaded_bytes : null,
            'output' => $viewer?->isAdmin() === true && in_array($state, ['updating', 'failed'], true) && filled($update?->output_tail)
                ? $secrets?->redact($update->output_tail)
                : null,
        ];

        if ($approved !== null) {
            $data['approvedSizeGb'] = $dataset->size_cap_gb;
        }

        return $data;
    }

    /** Whether an admin has something to approve. A dataset that somebody turned off, or that is blocked, does not count. */
    public static function needsApproval(Repository $repository, ?User $viewer): bool
    {
        if ($viewer?->isAdmin() !== true) {
            return false;
        }

        $config = DatasetConfig::fromStorage($repository);

        return $config !== null && in_array(self::state(self::datasetOf($repository, $config), $config, []), ['approval', 'changed'], true);
    }

    private static function datasetOf(Repository $repository, ?DatasetConfig $config): Dataset
    {
        return ($repository->dataset ?? new Dataset(['secret_names' => $config?->loginNames()]))->setRelation('repository', $repository);
    }

    /**
     * @param  list<string>  $missing
     * @return 'none'|'removed'|'blocked'|'approval'|'changed'|'off'|'updating'|'missing_login'|'paused'|'failed'|'queued'|'ready'
     */
    private static function state(Dataset $dataset, ?DatasetConfig $config, array $missing): string
    {
        return match (true) {
            $config === null => $dataset->exists ? 'removed' : 'none',
            DatasetUpdates::publicRefusal($dataset, $config->loginNames()) !== null => 'blocked',
            // Only an approval plans a check, and turning updates off leaves that time in place.
            ! $dataset->isEnabled() => $dataset->next_check_at === null ? 'approval' : 'off',
            $dataset->needsApproval($config) => 'changed',
            $dataset->activeUpdate() !== null => 'updating',
            $missing !== [] => 'missing_login',
            // The reason of a missing value stays on the row for up to a minute after somebody added it.
            $dataset->pause_reason !== null && ! str_starts_with($dataset->pause_reason, DatasetUpdates::NO_VALUE) => 'paused',
            $dataset->failed_attempts > 0 && $dataset->last_error !== null => 'failed',
            $dataset->current_version_id === null => 'queued',
            default => 'ready',
        };
    }
}
