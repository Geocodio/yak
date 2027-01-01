<?php

namespace App\Models;

use App\Enums\FeedbackIntent;
use Carbon\CarbonImmutable;
use Database\Factories\PrTeammateReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A review a person other than Yak submitted on a pull request a thread holds.
 *
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property int $github_review_id
 * @property string $author_login
 * @property int|null $author_github_id numeric GitHub id; a row without one starts nothing
 * @property bool|null $author_permitted the verdict at the last sync, for display only
 * @property string $state approved, changes_requested, commented or dismissed
 * @property string|null $body
 * @property string|null $commit_sha
 * @property string|null $url
 * @property CarbonImmutable|null $submitted_at
 * @property FeedbackIntent|null $intent null until Yak has read it
 * @property string|null $clash the group of comments that want different things on one place
 * @property string|null $read_hash the text the intent was read from
 */
class PrTeammateReview extends Model
{
    /** @use HasFactory<PrTeammateReviewFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'author_permitted' => 'boolean', 'intent' => FeedbackIntent::class];
    }
}
