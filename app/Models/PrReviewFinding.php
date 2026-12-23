<?php

namespace App\Models;

use App\Models\Scopes\VisibleRepoColumnScope;
use App\Services\ReviewFindings\ReferencedLines;
use App\Services\Threads\ThreadPageRevision;
use Carbon\CarbonImmutable;
use Database\Factories\PrReviewFindingFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One finding of one Yak review round, wherever it was placed: an inline comment (linked to its
 * `pr_review_comments` row), the review body, the nitpicks block, or cut by the cap and never posted.
 *
 * @property int $id
 * @property int $pr_review_id
 * @property int|null $pr_review_comment_id
 * @property int|null $pr_review_candidate_id
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property int $round
 * @property string $review_scope full or incremental
 * @property string $source fast or deep
 * @property int|null $finding_number the number in the first review's list, when the finding was counted
 * @property string $file_path
 * @property int|null $start_line
 * @property int $line_number
 * @property string $severity must_fix, should_fix or consider
 * @property string $category
 * @property string $body
 * @property bool $is_suggestion
 * @property bool $is_question
 * @property string $placement inline, body, nitpick or capped
 * @property string|null $resolution_status
 * @property string|null $lines_hash
 * @property string|null $proof_status
 * @property CarbonImmutable|null $created_at
 */
#[ScopedBy(VisibleRepoColumnScope::class)]
class PrReviewFinding extends Model
{
    /** @use HasFactory<PrReviewFindingFactory> */
    use HasFactory;

    public const PLACEMENT_INLINE = 'inline';

    public const PLACEMENT_BODY = 'body';

    public const PLACEMENT_NITPICK = 'nitpick';

    /** Cut by `max_findings_per_review`: stored, never posted. */
    public const PLACEMENT_CAPPED = 'capped';

    public const SOURCE_FAST = 'fast';

    public const SOURCE_DEEP = 'deep';

    public const STATUS_WONT_FIX = 'wont_fix';

    /** A person decided not to act on the finding; Yak's gates count it as closed. */
    public const CLOSED_STATUSES = ['fixed', 'withdrawn', self::STATUS_WONT_FIX];

    /** What a review of the whole pull request does not clear: a review left it open, or a person answered "won't fix". */
    public const STANDING_STATUSES = ['still_outstanding', 'untouched', self::STATUS_WONT_FIX];

    protected $guarded = [];

    /**
     * A finding that is settled changes the counts a thread page shows.
     */
    protected static function booted(): void
    {
        static::updated(function (self $finding): void {
            if ($finding->wasChanged('resolution_status')) {
                ThreadPageRevision::bumpForPullRequest($finding->pr_url);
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
            'is_question' => 'boolean',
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

    /**
     * @return HasMany<PrReviewRating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(PrReviewRating::class);
    }

    /**
     * @return BelongsTo<PrReviewCandidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(PrReviewCandidate::class, 'pr_review_candidate_id');
    }

    /**
     * Findings nobody has settled: not fixed, withdrawn or answered with "don't fix".
     *
     * @param  Builder<PrReviewFinding>  $query
     * @return Builder<PrReviewFinding>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where(fn (Builder $open) => $open->whereNull('resolution_status')->orWhereNotIn('resolution_status', self::CLOSED_STATUSES));
    }

    /**
     * The must-fix and should-fix findings without a comment of their own, such as those listed in the review's text,
     * since the last review of the whole pull request. That review read the code of every earlier one again; an earlier
     * one that a review called open, or a person will not fix, stays until a review closes it.
     *
     * @param  Builder<PrReviewFinding>  $query
     * @return Builder<PrReviewFinding>
     */
    public function scopeWithoutThread(Builder $query, string $prUrl): Builder
    {
        return $query->where('pr_url', $prUrl)
            ->whereNull('pr_review_comment_id')
            ->whereIn('severity', ['must_fix', 'should_fix'])
            ->where(fn (Builder $standing) => $standing
                ->where('pr_review_id', '>=', (int) PrReview::query()->withoutGlobalScopes()->where('pr_url', $prUrl)->where('review_scope', 'full')->max('id'))
                ->orWhereIn('resolution_status', self::STANDING_STATUSES));
    }

    /**
     * Which finding each finding of a pull request raises again.
     *
     * @return array<int, int> id => the id of the earlier finding
     */
    public static function repeatsOf(string $prUrl): array
    {
        return self::query()->where('pr_url', $prUrl)->whereNotNull('repeats_finding_id')->pluck('repeats_finding_id', 'id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The findings that raised the same problem before this one, the latest first.
     *
     * @param  array<int, int>  $repeats  {@see repeatsOf()}
     * @return list<int>
     */
    public static function earlierIds(int $id, array $repeats): array
    {
        $earlier = [];

        while (($id = $repeats[$id] ?? null) !== null && ! in_array($id, $earlier, true)) {
            $earlier[] = $id;
        }

        return $earlier;
    }

    /** An optional remark. It is fixed beside other work and holds nothing back on its own. */
    public function isNit(): bool
    {
        return ! $this->is_question && $this->severity === 'consider';
    }

    public function isOpen(): bool
    {
        return ! in_array($this->resolution_status, self::CLOSED_STATUSES, true);
    }

    /**
     * Records a "don't fix" answer. The hash of the referenced lines lets later reviews skip the finding until those
     * lines change; the linked comment row, which the existing reads use, follows.
     *
     * @param  string  $fileContent  the file at the commit the answer was given on
     */
    public function markWontFix(string $fileContent): void
    {
        $this->update([
            'resolution_status' => self::STATUS_WONT_FIX,
            'lines_hash' => ReferencedLines::hash($fileContent, $this->start_line ?? $this->line_number, $this->line_number),
        ]);

        $this->comment?->update(['resolution_status' => self::STATUS_WONT_FIX]);
    }

    /**
     * Whether a won't-fix finding still points at the lines it was answered on, so a review need not raise it again.
     * A finding with no recorded lines never suppresses.
     *
     * @param  string  $fileContent  the file at the commit under review
     */
    public function isStillCoveredByWontFix(string $fileContent): bool
    {
        return $this->resolution_status === self::STATUS_WONT_FIX
            && $this->lines_hash !== null
            && hash_equals($this->lines_hash, ReferencedLines::hash($fileContent, $this->start_line ?? $this->line_number, $this->line_number));
    }
}
