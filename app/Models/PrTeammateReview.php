<?php

namespace App\Models;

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
        return ['submitted_at' => 'datetime', 'author_permitted' => 'boolean'];
    }
}
