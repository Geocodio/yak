<?php

namespace App\Models;

use App\Enums\ThreadState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The state of a root thread for one person as last recorded, and since when.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $user_id
 * @property ThreadState $state
 * @property bool $is_dusty
 * @property CarbonImmutable $state_since
 */
class ThreadViewerState extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ThreadState::class,
            'is_dusty' => 'boolean',
            'state_since' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
