<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PrReviewRatingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's thumbs up or down on one finding; the latest answer of a person replaces the earlier one. The reason
 * and note of a thumbs down live here only. `github_status` is `pending` while the reaction is posted as the person,
 * `posted` once GitHub took it, `failed` when it did not, and `yak_only` when there is nothing to post it to.
 *
 * @property int $id
 * @property int $pr_review_finding_id
 * @property int $user_id
 * @property string|null $github_login
 * @property 'up'|'down' $value
 * @property string|null $reason
 * @property string|null $note
 * @property int|null $github_reaction_id
 * @property string|null $github_reaction_content
 * @property string|null $github_status
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PrReviewRating extends Model
{
    /** @use HasFactory<PrReviewRatingFactory> */
    use HasFactory;

    /** The one-tap reasons of a thumbs down, by the word the page shows. */
    public const REASONS = [
        'wrong' => 'Wrong',
        'noise' => 'Noise / nitpick',
        'wrong_severity' => 'Wrong severity',
        'already_handled' => 'Already handled',
    ];

    protected $guarded = [];

    /**
     * @return BelongsTo<PrReviewFinding, $this>
     */
    public function finding(): BelongsTo
    {
        return $this->belongsTo(PrReviewFinding::class, 'pr_review_finding_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
