<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadConnectionUseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A connection that a thread family has used, so the family keeps the rules of a sensitive one.
 *
 * @property int $id
 * @property int $root_thread_id
 * @property int $connection_id
 * @property int|null $first_used_by_user_id
 * @property CarbonImmutable|null $created_at
 */
class ThreadConnectionUse extends Model
{
    /** @use HasFactory<ThreadConnectionUseFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function rootThread(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'root_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
