<?php

namespace App\Models;

use App\Models\Scopes\VisibleRepoColumnScope;
use Carbon\CarbonImmutable;
use Database\Factories\PullRequestFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A pull request of a repository on Yak, with or without a thread, as GitHub last described it. Logins are stored in
 * lower case and without the `[bot]` suffix, so compare them with {@see self::login()}.
 *
 * @property int $id
 * @property string $repo
 * @property int $number
 * @property string $title
 * @property string $url
 * @property string $author_login
 * @property string $state open, closed or merged
 * @property bool $is_draft
 * @property string $head_ref
 * @property string $head_sha
 * @property string $base_ref
 * @property int $additions
 * @property int $deletions
 * @property int $changed_files
 * @property int $commits
 * @property string|null $checks passing, failing or pending; null when the head has none
 * @property list<string>|null $requested_reviewers logins, and `team:{slug}` for a team
 * @property list<string>|null $assignees
 * @property array<string, array{state: string, commitSha: string|null, commits: int|null, dismissed: bool, name: string, commented?: array{commitSha: string|null, commits: int|null}}>|null $reviews by login
 * @property list<string>|null $linear_issues
 * @property array<string, int>|null $unsent_comments review comments not sent yet, by login
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $github_updated_at
 */
#[ScopedBy(VisibleRepoColumnScope::class)]
class PullRequest extends Model
{
    /** @use HasFactory<PullRequestFactory> */
    use HasFactory;

    protected $guarded = [];

    /** One person never gets the number of another. */
    protected $hidden = ['unsent_comments'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'is_draft' => 'boolean',
            'requested_reviewers' => 'array',
            'assignees' => 'array',
            'reviews' => 'array',
            'linear_issues' => 'array',
            'unsent_comments' => 'array',
            'opened_at' => 'immutable_datetime',
            'github_updated_at' => 'immutable_datetime',
        ];
    }

    public static function login(?string $login): string
    {
        return (string) preg_replace('/\[bot\]$/', '', mb_strtolower((string) $login));
    }

    /**
     * @param  Builder<PullRequest>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('state', 'open');
    }

    /** @return array{state: string, commitSha: string|null, commits: int|null, dismissed: bool, name: string, commented?: array{commitSha: string|null, commits: int|null}}|null */
    public function reviewOf(string $login): ?array
    {
        return $this->reviews[$login] ?? null;
    }

    /**
     * The newest commit this person reviewed or commented on, and how many commits there were then.
     *
     * @return array{commitSha: string|null, commits: int|null}|null
     */
    public function lastSeenBy(string $login): ?array
    {
        $review = $this->reviewOf($login);

        return $review['commented'] ?? $review;
    }

    public function hasNewCommitsSince(string $login): bool
    {
        $seen = $this->lastSeenBy($login);

        return $seen !== null && $seen['commitSha'] !== $this->head_sha;
    }

    public function isRequestedFrom(string $login): bool
    {
        return in_array($login, $this->requested_reviewers ?? [], true);
    }

    /** A pull request that Yak opened under its own account is assigned to the person who it was made for. */
    public function isAssignedByYak(string $login, string $bot): bool
    {
        return $this->author_login === $bot && in_array($login, $this->assignees ?? [], true);
    }

    /**
     * Whether it waits for this person's review: they are asked and did not answer, or they did not approve and new
     * commits arrived since. An approval keeps it away until somebody asks again, also when GitHub dismissed it.
     */
    public function isWaitingFor(string $login, string $bot): bool
    {
        if ($this->author_login === $login) {
            return false;
        }

        if ($this->isRequestedFrom($login)) {
            return true;
        }

        $review = $this->reviewOf($login);

        if ($review === null) {
            return $this->isAssignedByYak($login, $bot);
        }

        return $review['state'] !== 'approved' && $this->hasNewCommitsSince($login);
    }
}
