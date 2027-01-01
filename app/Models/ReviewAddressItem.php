<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReviewAddressItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * One item of an address turn's plan: a Yak finding (`finding:<id>`), a teammate's review thread (`thread:<id>`),
 * the text of a teammate's review (`review:<id>`) or a comment on the pull request itself (`comment:<id>`). The plan card shows it with what Yak decided and why.
 *
 * @property int $id
 * @property int $thread_id
 * @property-read Thread|null $thread
 * @property int|null $task_run_id
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property string $item_key
 * @property string $kind finding, teammate_thread, teammate_review or teammate_comment
 * @property string $source yak, deep or teammate
 * @property string|null $author_login
 * @property string|null $severity
 * @property bool $is_question
 * @property string|null $file_path
 * @property int|null $line_number
 * @property string $summary
 * @property string $status
 * @property string|null $why
 * @property string|null $review_answer what the next review said when the fix did not settle the finding
 * @property string|null $sha
 * @property bool $as_suggested the fix was Yak's own suggestion, applied as written
 * @property string|null $reply_body
 * @property string|null $released_text what somebody from outside wrote, as the person read it who let Yak fix it
 * @property string|null $reply_status ready, posting, posted, failed or withdrawn
 * @property int|null $reply_github_id
 * @property string|null $reply_error
 * @property int|null $reply_decided_by_user_id
 * @property int|null $taken_off_by_user_id
 * @property array{label: string, reason: string, options: list<array{label: string, description: string}>}|null $choice what Yak picked between real alternatives, and the other options
 * @property string|null $request what a person pressed and the next fix turn takes up: `fix`, `revert` or `option:<label>`
 * @property int|null $requested_by_user_id
 * @property list<string>|null $comment_authors everybody whose comment Yak was given for a teammate's item; kept when the comment goes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReviewAddressItem extends Model
{
    /** @use HasFactory<ReviewAddressItemFactory> */
    use HasFactory;

    /** What Yak may set with mark_review_item. */
    public const MARKS = ['fixing', 'fixed', 'wont_fix', 'handled', 'skipped', 'held'];

    /** Statuses where the item is still Yak's to work on. */
    public const OPEN_STATUSES = ['queued', 'fixing', 'asking'];

    public const KIND_FINDING = 'finding';

    public const KIND_TEAMMATE_THREAD = 'teammate_thread';

    public const KIND_TEAMMATE_REVIEW = 'teammate_review';

    public const KIND_TEAMMATE_COMMENT = 'teammate_comment';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_question' => 'boolean',
            'as_suggested' => 'boolean',
            'choice' => 'array',
            'comment_authors' => 'array',
        ];
    }

    /** @return BelongsTo<Thread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * The last word on every item of a pull request, one row per item. A row that only waited in a plan says nothing, so
     * it never hides what an earlier turn decided; it counts for an item that has no other word.
     *
     * @return Collection<string, ReviewAddressItem> by item key
     */
    public static function lastWords(string $prUrl): Collection
    {
        return self::query()->where('pr_url', $prUrl)->lastWordLast()->get()->keyBy('item_key');
    }

    /**
     * The pushed fixes of each finding, the oldest first and one per turn, also the fixes of an earlier finding that it
     * raises again. A fix that a person had reverted or made another way before a review refused it did not fail, so it is
     * left out.
     *
     * @param  list<string>  $keys
     * @return array<string, Collection<int, ReviewAddressItem>> by item key
     */
    public static function fixesOf(string $prUrl, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $repeats = PrReviewFinding::repeatsOf($prUrl);
        $rows = self::query()->where('pr_url', $prUrl)->where('kind', self::KIND_FINDING)
            ->where(fn (Builder $query) => $query->where('status', 'fixed')->orWhere(fn (Builder $reverted) => $reverted->where('request', 'revert')->where('status', 'wont_fix')))
            ->orderBy('id')->get()->toBase();
        $fixed = $rows->filter(function (self $item) use ($rows): bool {
            $next = $rows->first(fn (self $later): bool => $later->item_key === $item->item_key && $later->id > $item->id);

            return $item->status === 'fixed' && ($item->review_answer !== null || $next?->isChangeOfFix() !== true);
        });
        $fixes = [];

        foreach (array_filter($keys, fn (string $key): bool => str_starts_with($key, 'finding:')) as $key) {
            $chain = [$key, ...array_map(fn (int $id): string => "finding:{$id}", PrReviewFinding::earlierIds((int) substr($key, 8), $repeats))];
            $fixes[$key] = $fixed->whereIn('item_key', $chain)->unique(fn (ReviewAddressItem $item): string => (string) ($item->task_run_id ?? "item-{$item->id}"))->values();
        }

        return $fixes;
    }

    /**
     * @param  Builder<ReviewAddressItem>  $query
     */
    public function scopeLastWordLast(Builder $query): void
    {
        $query->orderByRaw("case when status = 'queued' and request is null then 0 else 1 end")->orderBy('id');
    }

    /** Whether a person asked to revert a fix, or to make it with another option, which says nothing about a fix that failed. */
    public function isChangeOfFix(): bool
    {
        return $this->request === 'revert' || str_starts_with((string) $this->request, 'option:');
    }

    public function isFromTeammate(): bool
    {
        return $this->source === 'teammate';
    }

    /**
     * The id of the row the key points at: a finding, or a teammate's thread, review or comment.
     */
    public function subjectId(): int
    {
        return (int) substr($this->item_key, (int) strpos($this->item_key, ':') + 1);
    }
}
