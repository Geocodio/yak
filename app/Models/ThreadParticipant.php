<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadParticipantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person who has acted in a thread. `position` is 1 for the first person,
 * 2 for the second, and so on.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $user_id
 * @property int $position
 * @property CarbonImmutable $first_acted_at
 */
class ThreadParticipant extends Model
{
    /** @use HasFactory<ThreadParticipantFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'first_acted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
