<?php

namespace App\Models;

use Database\Factories\ReviewCaseSetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The cases Yak picked for one commit of a pull request, or the one case a person asked for.
 *
 * @phpstan-import-type Plan from \App\Services\Reviews\App\ReviewCasePlan
 *
 * @property int $pr_number
 * @property 'failed'|'picking'|'ready' $status
 * @property Plan|null $plan
 * @property-read Repository $repository
 */
class ReviewCaseSet extends Model
{
    /** @use HasFactory<ReviewCaseSetFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan' => 'array', 'pr_number' => 'integer'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function yakTask(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }
}
