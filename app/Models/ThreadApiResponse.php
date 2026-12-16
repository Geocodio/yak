<?php

namespace App\Models;

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadApiResponseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One send of a ThreadApiRequest: the exact request as sent, and what came back. The request columns never change
 * after the row is created. The test key is never stored, only its label.
 *
 * @property int $id
 * @property string $public_id
 * @property int $thread_id
 * @property int $thread_api_request_id
 * @property string $client_key Idempotency key; unique within the thread.
 * @property ApiRequestSender $sent_by
 * @property int|null $sent_by_user_id
 * @property int|null $task_run_id
 * @property string $method
 * @property string $path
 * @property list<array{name: string, value: string, isOn: bool}>|null $parameters
 * @property list<array{name: string, value: string, isOn: bool}>|null $headers
 * @property string|null $body
 * @property string|null $key_label
 * @property int|null $expected_status Set for Yak only.
 * @property ApiResponseState $state
 * @property int|null $status
 * @property string|null $response_headers JSON list of `{name, value}` pairs in the order they arrived.
 * @property string|null $response_body
 * @property int $body_bytes The full size of the response body, also when it was cut.
 * @property int $cut_bytes How many bytes were left out.
 * @property bool $is_body_cut
 * @property string|null $content_type
 * @property int|null $duration_ms
 * @property string|null $error
 * @property string|null $code_fingerprint
 * @property int|null $base_branch_port Set when the send goes to the default branch on this port of 127.0.0.1.
 * @property list<string>|null $shown_paths
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ThreadApiResponse extends Model
{
    /** @use HasFactory<ThreadApiResponseFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /** The thread is always the request's: it is copied here and never passed separately. */
    protected static function booted(): void
    {
        static::creating(function (self $response): void {
            $response->thread_id = ThreadApiRequest::query()->whereKey($response->thread_api_request_id)->value('thread_id');
        });
    }

    /**
     * Responses sent to the default branch for a walkthrough recording (`base:<sha>`) are for the export only: the
     * panel, the cards, the notes and the comparisons never show them.
     *
     * @param  Builder<ThreadApiResponse>  $query
     */
    public function scopeNotBaseBranch(Builder $query): void
    {
        $query->where(fn (Builder $inner) => $inner->whereNull($query->qualifyColumn('code_fingerprint'))->orWhere($query->qualifyColumn('code_fingerprint'), 'not like', 'base:%'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_by' => ApiRequestSender::class,
            'state' => ApiResponseState::class,
            'parameters' => 'array',
            'headers' => 'array',
            'shown_paths' => 'array',
            'is_body_cut' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ThreadApiRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ThreadApiRequest::class, 'thread_api_request_id');
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
