<?php

namespace App\Models;

use App\Enums\DatasetUpdateStatus;
use Carbon\CarbonImmutable;
use Database\Factories\DatasetUpdateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of a dataset's download command in a temporary data sandbox.
 *
 * @property int $id
 * @property int $dataset_id
 * @property DatasetUpdateStatus $status
 * @property string|null $sandbox_name
 * @property string|null $fingerprint
 * @property string|null $snapshot_name
 * @property list<string>|null $wanted_versions
 * @property string|null $commit_sha
 * @property int|null $downloaded_bytes
 * @property string|null $error
 * @property string|null $output_tail
 * @property array<string, string>|null $login_values the logins it started with, kept only while it runs, for redaction
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property-read Dataset $dataset
 */
class DatasetUpdate extends Model
{
    /** @use HasFactory<DatasetUpdateFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['login_values'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DatasetUpdateStatus::class,
            'wanted_versions' => 'array',
            'login_values' => 'encrypted:array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Dataset, $this> */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }
}
