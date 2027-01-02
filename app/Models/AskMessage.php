<?php

namespace App\Models;

use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Services\Repositories\RepositoryPeople;
use Carbon\CarbonImmutable;
use Database\Factories\AskMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One question of a person to Yak and its answer. Only that person may read it, admins included, so read it through
 * {@see User::askMessages()}. The text is encrypted: a query log or a database page never shows it.
 *
 * @property int $id
 * @property int $user_id
 * @property AskMessageState $state
 * @property string $question
 * @property string|null $answer
 * @property string|null $activity What Yak does now, such as "Reading a thread".
 * @property AskFailure|null $failure
 * @property CarbonImmutable|null $retry_at When an account at its limit works again.
 * @property string|null $page_path The page of Yak the person had open.
 * @property string|null $page_title
 * @property int $attempts
 * @property bool $is_new_session Whether Claude had to start for this question.
 * @property int $asked_at_ms Unix time in milliseconds; the three times below count from it.
 * @property int|null $first_sign_ms
 * @property int|null $first_word_ms
 * @property int|null $answer_ms
 * @property CarbonImmutable|null $finished_at
 * @property int|null $thread_id The thread the person started from this question.
 * @property CarbonImmutable|null $seen_at When the person saw the answer, or that there is none.
 * @property string|null $send_key
 * @property list<int>|null $sensitive_connection_ids The sensitive connections whose data the answer can hold.
 * @property list<int>|null $repository_ids The repositories whose content the answer can hold.
 * @property array{title: string, description: string, repo: string|null, kind: 'fix'|'research', files?: list<int>}|null $thread_draft The thread Yak prepared with its answer. The person starts it.
 * @property int|null $review_repository_id With `review_number`, the pull request this question is about.
 * @property int|null $review_number
 * @property string|null $review_place Such as `code:{path}:{side}:{line}` or `all`.
 * @property string|null $review_quote The words the person asked about, as they were then.
 * @property CarbonImmutable $created_at
 */
class AskMessage extends Model
{
    /** @use HasFactory<AskMessageFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'state' => AskMessageState::class,
            'question' => 'encrypted',
            'answer' => 'encrypted',
            'page_path' => 'encrypted',
            'page_title' => 'encrypted',
            'thread_draft' => 'encrypted:array',
            'review_repository_id' => 'integer',
            'review_number' => 'integer',
            'review_place' => 'encrypted',
            'review_quote' => 'encrypted',
            'failure' => AskFailure::class,
            'retry_at' => 'immutable_datetime',
            'attempts' => 'integer',
            'is_new_session' => 'boolean',
            'asked_at_ms' => 'integer',
            'first_sign_ms' => 'integer',
            'first_word_ms' => 'integer',
            'answer_ms' => 'integer',
            'finished_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
            'sensitive_connection_ids' => 'array',
            'repository_ids' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public static function nowInMilliseconds(): int
    {
        return (int) now()->getTimestampMs();
    }

    public function millisecondsSinceAsked(): int
    {
        return max(0, self::nowInMilliseconds() - $this->asked_at_ms);
    }

    /**
     * Records sensitive connections before their data reaches Claude. Two tools can answer at the same time.
     *
     * @param  iterable<int>  $connectionIds
     */
    public function addSensitiveConnections(iterable $connectionIds): void
    {
        $this->addIds('sensitive_connection_ids', $connectionIds);
    }

    /**
     * Records repositories before their content reaches Claude, so the answer is carried on only while the person can open them.
     *
     * @param  iterable<int>  $repositoryIds
     */
    public function addRepositories(iterable $repositoryIds): void
    {
        $this->addIds('repository_ids', $repositoryIds);
    }

    public function addRepositoriesOf(Thread $thread): void
    {
        $this->addRepositories(Repository::query()->withoutVisibilityScope()->whereIn('slug', app(RepositoryPeople::class)->repositoriesOfFamily($thread))->pluck('id'));
    }

    /**
     * @param  'sensitive_connection_ids'|'repository_ids'  $column
     * @param  iterable<int>  $ids
     */
    private function addIds(string $column, iterable $ids): void
    {
        $added = collect($ids);

        if ($added->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($column, $added): void {
            $fresh = self::query()->lockForUpdate()->find($this->id);
            $known = $column === 'repository_ids' ? $fresh?->repository_ids : $fresh?->sensitive_connection_ids;
            $fresh?->update([$column => $added->merge($known ?? [])->unique()->sort()->values()->all()]);
        });
    }

    public function isAboutReview(): bool
    {
        return $this->review_number !== null;
    }

    /** Whether the person did not see yet how this question ended. */
    public function isNew(): bool
    {
        return $this->seen_at === null && in_array($this->state, [AskMessageState::Answered, AskMessageState::Failed], true);
    }

    /** @param  Builder<AskMessage>  $query */
    #[Scope]
    protected function unseen(Builder $query): void
    {
        $query->whereNull('seen_at')->whereIn('state', [AskMessageState::Answered, AskMessageState::Failed]);
    }

    /** @return HasMany<AskPicture, $this> Load it with {@see AskPicture::WITHOUT_BODY} for a list. */
    public function pictures(): HasMany
    {
        return $this->hasMany(AskPicture::class)->oldest('id');
    }

    /** @return HasMany<TaskAttachment, $this> The files the person sent with the question. */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class)->oldest('id');
    }

    /** @return BelongsTo<Thread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
