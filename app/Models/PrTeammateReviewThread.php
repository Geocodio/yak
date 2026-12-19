<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PrTeammateReviewThreadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A review thread a person other than Yak opened on a pull request a thread holds: its first comment, whether GitHub
 * calls it resolved, and every comment in it.
 *
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property string $github_thread_id
 * @property int $github_comment_id the first comment of the thread
 * @property int|null $github_review_id the review that comment belongs to
 * @property string $author_login
 * @property string|null $review_state state of that review: approved, changes_requested, commented
 * @property string $body
 * @property string|null $file_path
 * @property int|null $line_number
 * @property string|null $diff_hunk
 * @property string|null $url
 * @property bool $is_resolved
 * @property bool $is_outdated
 * @property string|null $resolved_by_login
 * @property list<array{id: int, author: string, body: string, url: string|null, createdAt: string|null}> $comments
 * @property CarbonImmutable|null $commented_at
 * @property CarbonImmutable|null $last_commented_at
 */
class PrTeammateReviewThread extends Model
{
    /** @use HasFactory<PrTeammateReviewThreadFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_resolved' => 'boolean',
            'is_outdated' => 'boolean',
            'comments' => 'array',
            'commented_at' => 'datetime',
            'last_commented_at' => 'datetime',
        ];
    }
}
