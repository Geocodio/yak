<?php

namespace App\Models;

use App\Services\Automations\AutomationAttention;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadViewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When a person last looked at a thread, so a finished turn they have not seen can ask for them.
 *
 * @property int $user_id
 * @property int $thread_id
 * @property CarbonImmutable $last_seen_at
 * @property int|null $last_read_sequence The thread's event sequence when the person last looked; null on rows written before it was stored.
 */
class ThreadView extends Model
{
    /** @use HasFactory<ThreadViewFactory> */
    use HasFactory;

    protected $guarded = [];

    public static function markSeen(User $user, Thread $thread): void
    {
        self::query()->updateOrCreate(
            ['user_id' => $user->id, 'thread_id' => $thread->id],
            ['last_seen_at' => now(), 'last_read_sequence' => (int) $thread->event_sequence],
        );

        app(AutomationAttention::class)->attendedThread($user, $thread);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime', 'last_read_sequence' => 'integer'];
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
