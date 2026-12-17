<?php

namespace App\Models;

use App\Models\Concerns\RecordsThreadStates;
use App\Models\Scopes\VisibleTaskChildScope;
use Carbon\CarbonInterface;
use Database\Factories\VideoMetricFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per RenderVideoJob attempt: how long the render took, what it
 * produced, or why it failed. Feeds the cost dashboard's Video panel.
 *
 * @property int $yak_task_id
 * @property int|null $artifact_id
 * @property string $status
 * @property int $render_ms
 * @property int|null $output_bytes
 * @property float|null $duration_seconds
 * @property int|null $tts_characters
 * @property string|null $error
 */
#[ScopedBy(VisibleTaskChildScope::class)]
class VideoMetric extends Model
{
    /** @use HasFactory<VideoMetricFactory> */
    use HasFactory;

    use RecordsThreadStates;

    public const string STATUS_RENDERED = 'rendered';

    public const string STATUS_FAILED = 'failed';

    /** A render that was owed but had no job left on the queue, and was queued again. */
    public const string STATUS_REQUEUED = 'requeued';

    protected $guarded = [];

    /**
     * The thread of the task, whose state waits on the walkthrough render.
     */
    protected function threadIdForStates(): ?int
    {
        $threadId = YakTask::query()->withoutGlobalScopes()->whereKey($this->yak_task_id)->value('thread_id');

        return $threadId === null ? null : (int) $threadId;
    }

    /**
     * A thread waits for its walkthrough before it asks for review, so a failed render moves its state.
     */
    protected function changesThreadStates(): bool
    {
        return $this->wasRecentlyCreated && $this->status === self::STATUS_FAILED;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['duration_seconds' => 'float', 'render_ms' => 'integer', 'output_bytes' => 'integer', 'tts_characters' => 'integer'];
    }

    /** @return BelongsTo<YakTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }

    /**
     * @param  Builder<VideoMetric>  $query
     * @return Builder<VideoMetric>
     */
    public function scopeBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query->whereBetween('created_at', [$start, $end]);
    }
}
