<?php

namespace App\Models;

use App\Enums\ThreadSessionKind;
use Database\Factories\ThreadSessionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Claude session id of a thread. Forks and compaction create new ones.
 *
 * @property int $thread_id
 * @property string $session_id
 * @property string|null $parent_session_id
 * @property ThreadSessionKind $kind
 * @property array{input: int, cacheRead: int, cacheCreation: int}|null $context_usage Input side of the session's latest assistant message, or what a compaction left; null until one is measured.
 * @property array{threshold: int|null, enabled: bool, model: string|null}|null $auto_compact When Claude Code compacts the session on its own, as the runner last read it; null until read.
 */
class ThreadSession extends Model
{
    /** @use HasFactory<ThreadSessionFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => ThreadSessionKind::class, 'context_usage' => 'array', 'auto_compact' => 'array'];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
