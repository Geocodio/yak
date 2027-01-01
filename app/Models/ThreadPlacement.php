<?php

namespace App\Models;

use App\Enums\PlacementReason;
use App\Services\Sandboxes\SandboxPlacement;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadPlacementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The server that Yak chose for a new sandbox of a thread, with the numbers of that moment.
 *
 * @phpstan-import-type Compared from SandboxPlacement
 *
 * @property int $id
 * @property int $thread_id
 * @property string $server
 * @property PlacementReason $reason
 * @property list<Compared> $compared
 * @property CarbonImmutable $created_at
 * @property-read Thread $thread
 */
class ThreadPlacement extends Model
{
    /** @use HasFactory<ThreadPlacementFactory> */
    use HasFactory, MassPrunable;

    public const int RETENTION_DAYS = 14;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason' => PlacementReason::class,
            'compared' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Thread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
