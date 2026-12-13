<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadPlanPartFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a plan: the work of one sub-thread, started or not yet.
 *
 * @property int $id
 * @property int $thread_plan_id
 * @property string $key
 * @property int $position
 * @property string $name
 * @property string $title
 * @property string $repo
 * @property string $brief
 * @property string|null $model
 * @property string|null $effort
 * @property list<string> $merge_after
 * @property string|null $why
 * @property int|null $child_thread_id
 * @property string|null $start_error
 * @property CarbonImmutable|null $left_out_at
 * @property int $send_backs
 * @property CarbonImmutable|null $sent_back_at
 * @property string|null $sent_back_sha
 */
class ThreadPlanPart extends Model
{
    /** @use HasFactory<ThreadPlanPartFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return BelongsTo<ThreadPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ThreadPlan::class, 'thread_plan_id');
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function childThread(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'child_thread_id')->withoutGlobalScopes();
    }

    /**
     * The next test of all parts waits until this part has pushed something other than what it has on GitHub now.
     */
    public function mustPushAgain(): void
    {
        $this->forceFill(['sent_back_at' => now(), 'sent_back_sha' => $this->childThread?->primaryRepository()->value('last_pushed_sha')])->save();
    }

    public function hasNotPushedSinceSentBack(): bool
    {
        return $this->childThread?->primaryRepository?->last_pushed_sha === $this->sent_back_sha;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['merge_after' => 'array', 'left_out_at' => 'immutable_datetime', 'sent_back_at' => 'immutable_datetime', 'position' => 'integer'];
    }
}
