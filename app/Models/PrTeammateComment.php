<?php

namespace App\Models;

use App\Enums\FeedbackIntent;
use Carbon\CarbonImmutable;
use Database\Factories\PrTeammateCommentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A comment a person other than Yak left on a pull request a thread holds, on the pull request itself and not on a line.
 *
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property int $github_comment_id
 * @property string $author_login
 * @property int|null $author_github_id numeric GitHub id; a row without one starts nothing
 * @property bool|null $author_permitted the verdict at the last sync, for display only
 * @property string $body
 * @property string|null $url
 * @property CarbonImmutable|null $commented_at
 * @property FeedbackIntent|null $intent null until Yak has read it
 * @property string|null $clash the group of comments that want different things on one place
 * @property string|null $read_hash the text the intent was read from
 */
class PrTeammateComment extends Model
{
    /** @use HasFactory<PrTeammateCommentFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['commented_at' => 'datetime', 'author_permitted' => 'boolean', 'intent' => FeedbackIntent::class];
    }
}
