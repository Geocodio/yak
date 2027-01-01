<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ConnectionCallFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call of a connection tool: the query without secrets, never the output.
 *
 * @property int $id
 * @property int $connection_id
 * @property int|null $user_id
 * @property int|null $thread_id
 * @property string $call_id
 * @property string $tool
 * @property string $input
 * @property bool $is_private From a person's private conversation, so the row does not say whose.
 * @property bool $is_error
 * @property string|null $error
 * @property int|null $duration_ms
 * @property int|null $automation_run_id The run of an automation that made the call.
 * @property CarbonImmutable|null $created_at
 */
class ConnectionCall extends Model
{
    /** @use HasFactory<ConnectionCallFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_error' => 'boolean', 'is_private' => 'boolean', 'created_at' => 'immutable_datetime'];
    }
}
