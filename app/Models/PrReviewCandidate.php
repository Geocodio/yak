<?php

namespace App\Models;

use Database\Factories\PrReviewCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cast-backed attributes are declared here because Larastan resolves casts
 * from the `$casts` property only.
 *
 * @property list<string> $raised_by
 */
class PrReviewCandidate extends Model
{
    /** @use HasFactory<PrReviewCandidateFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raised_by' => 'array',
        ];
    }

    /**
     * @return BelongsTo<PrReview, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(PrReview::class, 'pr_review_id');
    }

    /**
     * @return BelongsTo<PrReviewComment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(PrReviewComment::class, 'pr_review_comment_id');
    }
}
