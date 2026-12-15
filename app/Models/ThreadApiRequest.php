<?php

namespace App\Models;

use App\Enums\ApiRequestSender;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadApiRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A named request in a thread's API client. Every send of it is a ThreadApiResponse row that holds the exact request.
 *
 * @property int $id
 * @property string $public_id
 * @property int $thread_id
 * @property string $app The name of the preview app that receives the request.
 * @property string $name
 * @property ApiRequestSender $created_by
 * @property int|null $created_by_user_id
 * @property int|null $source_request_id The request this one was changed from.
 * @property bool $is_kept False for a request that Claude sent to explore: it is not listed and is deleted with its answer.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ThreadApiRequest extends Model
{
    /** @use HasFactory<ThreadApiRequestFactory> */
    use HasFactory, HasPublicId;

    /** How many responses a request keeps, besides the first one of a request made by Yak and the ones a note points to. */
    public const KEPT_RESPONSES = 10;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_by' => ApiRequestSender::class,
            'is_kept' => 'boolean',
        ];
    }

    /** A request that was not kept cannot be reached by its id. */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->where('is_kept', true);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_request_id');
    }

    /**
     * @return HasMany<ThreadApiResponse, $this>
     */
    public function responses(): HasMany
    {
        return $this->hasMany(ThreadApiResponse::class)->orderByDesc('id');
    }

    /**
     * @return HasOne<ThreadApiResponse, $this>
     */
    public function firstResponse(): HasOne
    {
        return $this->hasOne(ThreadApiResponse::class)->oldestOfMany();
    }

    /**
     * @return HasOne<ThreadApiResponse, $this>
     */
    public function latestResponse(): HasOne
    {
        return $this->hasOne(ThreadApiResponse::class)->ofMany(['id' => 'max'], fn ($query) => $query->notBaseBranch());
    }

    /**
     * Deletes the responses past the newest ten. The first response of a request made by Yak stays, so does any
     * response that a note points to, and a response that has not finished is never deleted.
     */
    public function trimResponses(): void
    {
        $keptIds = $this->responses()->limit(self::KEPT_RESPONSES)->pluck('id');

        if ($this->created_by === ApiRequestSender::Yak) {
            $firstId = $this->firstResponse()->value('id');

            if ($firstId !== null) {
                $keptIds->push($firstId);
            }
        }

        $responses = $this->responses()->get(['id', 'public_id', 'state']);
        $notedKeys = ThreadNote::query()
            ->where('thread_id', $this->thread_id)
            ->whereNotNull('anchor->responseId')
            ->get(['anchor'])
            ->map(fn (ThreadNote $note): string => (string) data_get($note->anchor, 'responseId', ''));

        $responses
            ->filter(fn (ThreadApiResponse $response): bool => $response->state->isFinal()
                && ! $keptIds->contains($response->id)
                && ! $notedKeys->contains((string) $response->id)
                && ! $notedKeys->contains($response->public_id))
            ->each(fn (ThreadApiResponse $response): ?bool => $response->delete());
    }
}
