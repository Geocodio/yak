<?php

namespace App\Models;

use App\Models\Concerns\BumpsPullRequestThreads;
use App\Models\Scopes\VisibleRepoColumnScope;
use App\Models\Scopes\VisibleTaskChildScope;
use Carbon\CarbonImmutable;
use Database\Factories\PrReviewFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cast-backed attributes are declared here because Larastan resolves casts
 * from the `$casts` property only -- it does not read the `casts()` method
 * form this model uses, so without these it infers the raw column types.
 *
 * @property string|null $merged_head_sha a later head that differs only by clean merges of the default branch
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $dismissed_at
 * @property CarbonImmutable|null $pr_closed_at
 * @property CarbonImmutable|null $pr_merged_at
 * @property array<string, mixed>|null $risk_assessment
 * @property array<string, mixed>|null $deep_review
 * @property array<string, mixed>|null $graphics
 * @property array<string, mixed>|null $pipeline
 */
#[ScopedBy([VisibleTaskChildScope::class, VisibleRepoColumnScope::class])]
class PrReview extends Model
{
    use BumpsPullRequestThreads;

    /** @use HasFactory<PrReviewFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'risk_assessment' => 'array',
            'deep_review' => 'array',
            'graphics' => 'array',
            'pipeline' => 'array',
            'submitted_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'pr_closed_at' => 'datetime',
            'pr_merged_at' => 'datetime',
        ];
    }

    /** Whether this review is the word on the commit: it read it, or nothing but the default branch was merged in since. */
    public function covers(?string $sha): bool
    {
        return $sha !== null && ($this->commit_sha_reviewed === $sha || $this->merged_head_sha === $sha);
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }

    /**
     * @return HasMany<PrReviewComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(PrReviewComment::class);
    }

    /**
     * @return HasMany<PrReviewFinding, $this>
     */
    public function findings(): HasMany
    {
        return $this->hasMany(PrReviewFinding::class);
    }

    /**
     * @return HasMany<PrReviewCandidate, $this>
     */
    public function candidates(): HasMany
    {
        return $this->hasMany(PrReviewCandidate::class);
    }
}
