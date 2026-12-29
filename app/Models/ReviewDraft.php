<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReviewDraftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What one person's review of one pull request holds in Yak. The comments with a line in the code live in the person's
 * pending review on GitHub; this keeps only what GitHub has no place for or did not take yet.
 *
 * @property int $user_id
 * @property int $repository_id
 * @property int $number
 * @property string|null $head_sha the newest commit on the person's screen when they last wrote a comment
 * @property array<string, bool>|null $viewed_changes by path, what the person marked and GitHub does not know yet
 * @property string|null $viewed_error why GitHub did not take those marks
 * @property string|null $self_reviewed_sha the head commit the person said is good, on their own pull request
 * @property CarbonImmutable|null $self_reviewed_at
 */
class ReviewDraft extends Model
{
    /** @use HasFactory<ReviewDraftFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['viewed_changes' => 'array', 'self_reviewed_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Without the visibility scope: a job has no person signed in.
     *
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<ReviewDraftComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ReviewDraftComment::class);
    }
}
