<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReviewTuningSuggestionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change the weekly "Tune PR reviews" check suggests. It is only a suggestion until an admin applies it.
 *
 * `scope` is `global` or the slug of one repository. `change` depends on `kind`: for `prompt` `{prompt: slug, edits:
 * [{find, replace}]}`, for `deep_review` and `tier` `{values: DeepReviewSettings layer}`, for `path_excludes`
 * `{patterns: list<string>}`. `evidence` lists the ids the suggestion rests on, such as `rating:12`, `finding:40` and
 * `miss:7`. `baseline` is the area's 👎 rate and misses for the four weeks before it was applied.
 *
 * @property int $id
 * @property int|null $yak_task_id
 * @property string $scope
 * @property 'prompt'|'deep_review'|'path_excludes'|'tier' $kind
 * @property string $title
 * @property string $why
 * @property array<string, mixed> $change
 * @property list<string> $evidence
 * @property 'new'|'applied'|'dismissed'|'reverted' $state
 * @property int|null $reverts_suggestion_id
 * @property int|null $applied_by_user_id
 * @property CarbonImmutable|null $applied_at
 * @property string|null $pull_request_url the pull request that made the change, for a change in a file of the repository
 * @property int|null $dismissed_by_user_id
 * @property CarbonImmutable|null $dismissed_at
 * @property CarbonImmutable|null $reverted_at
 * @property array{downRate: float|null, votes: int, misses: int}|null $baseline
 * @property CarbonImmutable|null $created_at
 */
class ReviewTuningSuggestion extends Model
{
    /** @use HasFactory<ReviewTuningSuggestionFactory> */
    use HasFactory;

    public const KINDS = ['prompt', 'deep_review', 'path_excludes', 'tier'];

    public const SCOPE_GLOBAL = 'global';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'change' => 'array',
            'evidence' => 'array',
            'baseline' => 'array',
            'applied_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
            'reverted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<ReviewTuningSuggestion>  $query
     * @return Builder<ReviewTuningSuggestion>
     */
    public function scopeNew(Builder $query): Builder
    {
        return $query->where('state', 'new');
    }

    public function isGlobal(): bool
    {
        return $this->scope === self::SCOPE_GLOBAL;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by_user_id');
    }

    /**
     * @return BelongsTo<ReviewTuningSuggestion, $this>
     */
    public function reverts(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverts_suggestion_id');
    }
}
