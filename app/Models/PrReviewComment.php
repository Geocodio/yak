<?php

namespace App\Models;

use Database\Factories\PrReviewCommentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrReviewComment extends Model
{
    /** @use HasFactory<PrReviewCommentFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * The finding row of an inline comment follows the comment's resolution, so the two never disagree.
     */
    protected static function booted(): void
    {
        // A person who cannot open a review's repository sees nothing it said. Jobs and commands see everything.
        static::addGlobalScope('visibleReview', function (Builder $comments): void {
            if (auth()->user() !== null) {
                $comments->whereIn('pr_review_comments.pr_review_id', PrReview::query()->select('pr_reviews.id'));
            }
        });

        static::updated(function (self $comment): void {
            if ($comment->wasChanged('resolution_status')) {
                PrReviewFinding::query()
                    ->where('pr_review_comment_id', $comment->id)
                    ->update(['resolution_status' => $comment->resolution_status]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_suggestion' => 'boolean',
            'last_polled_at' => 'datetime',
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
     * @return HasMany<PrReviewCommentReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(PrReviewCommentReaction::class);
    }
}
