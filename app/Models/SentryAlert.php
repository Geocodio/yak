<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SentryAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Sentry alert (workflow) that Yak keeps for one linked Sentry project, and what it last sent.
 *
 * @property int $repository_id
 * @property string $project_slug
 * @property string|null $workflow_id
 * @property 'pending'|'active'|'failed'|'disabled' $status
 * @property string|null $error
 * @property array<string, mixed>|null $synced_policy
 * @property CarbonImmutable|null $synced_at
 */
class SentryAlert extends Model
{
    /** @use HasFactory<SentryAlertFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['synced_policy' => 'array', 'synced_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
