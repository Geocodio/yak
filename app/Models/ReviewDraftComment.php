<?php

namespace App\Models;

use App\Services\Reviews\ReviewPlace;
use Database\Factories\ReviewDraftCommentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment, or a change to one, that the person's pending review on GitHub does not hold as it is here. The row goes away
 * once GitHub has it.
 *
 * @property int $review_draft_id
 * @property string $uuid
 * @property string $place where it belongs, see {@see ReviewPlace}
 * @property int|null $start_line the first line of a comment on several lines
 * @property string|null $head_sha the commit whose diff the person had on screen
 * @property string $body
 * @property string|null $quote the text the comment is about, for a place GitHub has no line for
 * @property string|null $github_node_id the comment on GitHub that this changes or deletes
 * @property string $state one of the constants below
 * @property string|null $error
 */
class ReviewDraftComment extends Model
{
    /** @use HasFactory<ReviewDraftCommentFactory> */
    use HasFactory;

    /** GitHub has no line for it: it goes in the text of the review. */
    public const string KEPT = 'kept';

    public const string SAVING = 'saving';

    public const string DELETING = 'deleting';

    public const string FAILED = 'failed';

    /** Still on GitHub, although the person deleted it. */
    public const string DELETE_FAILED = 'delete_failed';

    /** GitHub has it: the row goes away once the pull request was read again. */
    public const string SAVED = 'saved';

    /** Taken off GitHub: the row hides the comment until the pull request was read again. */
    public const string DELETED = 'deleted';

    protected $guarded = [];

    /**
     * @return BelongsTo<ReviewDraft, $this>
     */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(ReviewDraft::class, 'review_draft_id');
    }
}
