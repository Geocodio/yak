<?php

namespace App\Models;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of an automation and what it came to.
 *
 * @property int $id
 * @property int $automation_id
 * @property Automation $automation
 * @property int|null $thread_id
 * @property int $after_turn_id The last turn of the thread when the run joined it; 0 for a run with a thread of its own.
 * @property AutomationRunReason $reason
 * @property AutomationRunState $state
 * @property string|null $headline
 * @property float|null $reading
 * @property string|null $payload
 * @property string|null $incident_key
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 */
class AutomationRun extends Model
{
    /** @use HasFactory<AutomationRunFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return BelongsTo<Automation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * The send key of the message that starts the run. The turn that takes the message keeps the key.
     */
    public function sendKey(): string
    {
        return "auto-{$this->automation_id}-{$this->id}";
    }

    /**
     * Whether the turn is the first turn of the run or a later one. A run that joins an open thread begins with the
     * turn that takes its message: a turn before that is somebody else's, also when it began after the run was queued.
     */
    public function hasBegunBy(TaskRun $turn): bool
    {
        return (int) $this->after_turn_id === 0 || ThreadTurnMessage::query()
            ->where('send_key', $this->sendKey())
            ->whereIn('task_run_id', TaskRun::query()->where('thread_id', $turn->thread_id)->where('id', '<=', $turn->id)->select('id'))
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => AutomationRunReason::class,
            'state' => AutomationRunState::class,
            'reading' => 'float',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
