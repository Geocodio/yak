<?php

namespace App\Models;

use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Services\Datasets\DatasetConfig;
use Carbon\CarbonImmutable;
use Database\Factories\DatasetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * The one dataset a repository declares in `.yak/config.yml`, held as one
 * Incus custom volume with a snapshot per version.
 *
 * @property int $id
 * @property int $repository_id
 * @property string $name
 * @property string|null $source_prefix
 * @property string|null $version_key
 * @property string $mount_path
 * @property int|null $declared_size_gb
 * @property int|null $size_cap_gb
 * @property string $volume_name
 * @property DatasetStatus $status
 * @property int|null $current_version_id
 * @property string|null $last_error
 * @property CarbonImmutable|null $last_fetched_at
 * @property string|null $command
 * @property string|null $version_file
 * @property list<string>|null $secret_names
 * @property int $check_every_hours
 * @property CarbonImmutable|null $enabled_at
 * @property int|null $enabled_by_user_id
 * @property list<string>|null $approved_secret_names
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $next_check_at
 * @property int $failed_attempts
 * @property string|null $pause_reason
 * @property CarbonImmutable|null $admins_notified_at
 * @property CarbonImmutable|null $used_login_at
 * @property-read Repository $repository
 */
class Dataset extends Model
{
    /** @use HasFactory<DatasetFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'absent', 'check_every_hours' => 24, 'failed_attempts' => 0];

    /**
     * Incus volume name for a repository's dataset; built from the repository id and slug output only.
     * The id keeps two slugs that Str::slug maps to the same text apart.
     */
    public static function volumeNameFor(Repository $repository): string
    {
        $slug = Str::slug((string) $repository->slug);

        return 'yak-data-' . $repository->id . ($slug === '' ? '' : '-' . $slug);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DatasetStatus::class,
            'last_fetched_at' => 'immutable_datetime',
            'secret_names' => 'array',
            'approved_secret_names' => 'array',
            'enabled_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'next_check_at' => 'immutable_datetime',
            'admins_notified_at' => 'immutable_datetime',
            'used_login_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /** @return HasMany<DatasetVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DatasetVersion::class);
    }

    /** @return BelongsTo<DatasetVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class, 'current_version_id');
    }

    /** @return HasMany<DatasetUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(DatasetUpdate::class);
    }

    public function activeUpdate(): ?DatasetUpdate
    {
        return $this->updates()
            ->whereIn('status', [DatasetUpdateStatus::Starting, DatasetUpdateStatus::Running])
            ->latest('id')
            ->first();
    }

    /**
     * Whether files in the volume came with a login: an update with a login started once (the mark stays, because
     * the volume is reused), or the config has login names now. `$namesNow` replaces the stored names.
     *
     * @param  list<string>|null  $namesNow
     */
    public function hasHadLogin(?array $namesNow = null): bool
    {
        return $this->used_login_at !== null || ($namesNow ?? $this->secret_names ?? []) !== [];
    }

    /**
     * Data with a login behind it never goes into the sandbox of a repository that is public now, whose
     * visibility is unknown, or that is gone. The visibility is read from the database now.
     */
    public function isWithheld(): bool
    {
        if (! $this->hasHadLogin()) {
            return false;
        }

        $repository = Repository::query()->find($this->repository_id);

        return $repository === null || $repository->isPublicOnGitHub();
    }

    public function isEnabled(): bool
    {
        return $this->enabled_at !== null;
    }

    /**
     * True when the repository's config asks for more than a person approved: never enabled, other
     * login names (in any order), or a size above the approved cap. A null cap approves any size.
     */
    public function needsApproval(DatasetConfig $config): bool
    {
        if (! $this->isEnabled()) {
            return true;
        }

        $approved = $this->approved_secret_names ?? [];
        $wanted = $config->loginNames();
        sort($approved);
        sort($wanted);

        if ($approved !== $wanted) {
            return true;
        }

        if ($this->size_cap_gb === null) {
            return false;
        }

        return $config->sizeGb === null || $config->sizeGb > $this->size_cap_gb;
    }
}
