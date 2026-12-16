<?php

namespace App\Models;

use App\Enums\ThreadAccessRequestStatus;
use App\Models\Concerns\RecordsThreadStates;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadAccessRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's latest request to be let into a private thread. `thread_id`
 * is always the root thread's id, because access covers the whole stack.
 * Asking again reuses the row.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $user_id
 * @property ThreadAccessRequestStatus $status
 * @property CarbonImmutable|null $decided_at
 */
class ThreadAccessRequest extends Model
{
    /** @use HasFactory<ThreadAccessRequestFactory> */
    use HasFactory;

    use RecordsThreadStates;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ThreadAccessRequestStatus::class,
            'decided_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }
}
