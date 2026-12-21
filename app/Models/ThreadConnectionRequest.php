<?php

namespace App\Models;

use App\Models\Concerns\RecordsThreadStates;
use Database\Factories\ThreadConnectionRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card in a thread: somebody must sign in to a connection, or Yak asks before it reads a sensitive one.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $connection_id
 * @property int|null $user_id
 * @property 'sign_in'|'sensitive' $kind
 * @property 'open'|'allowed'|'declined'|'done' $state
 * @property int|null $decided_by_user_id
 * @property int|null $task_run_id the turn that last asked for the card
 */
class ThreadConnectionRequest extends Model
{
    /** @use HasFactory<ThreadConnectionRequestFactory> */
    use HasFactory;

    use RecordsThreadStates;

    protected $guarded = [];

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
