<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationFollowUpFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One more run of an automation that a run asked for with `schedule_follow_up`. It waits here until it is due, and
 * then starts as an ordinary run, which counts toward the runs a day.
 *
 * @property int $id
 * @property int $automation_id
 * @property int|null $automation_run_id The run that asked for it.
 * @property string|null $repository
 * @property string $why
 * @property CarbonImmutable $due_at
 * @property CarbonImmutable|null $started_at
 * @property Automation $automation
 */
class AutomationFollowUp extends Model
{
    /** @use HasFactory<AutomationFollowUpFactory> */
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['due_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime'];
    }
}
