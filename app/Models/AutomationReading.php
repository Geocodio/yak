<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationReadingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A number that a run recorded with `record_reading`, for the chart of the automation.
 *
 * @property int $id
 * @property int $automation_id
 * @property int|null $automation_run_id
 * @property string|null $repository
 * @property string $name
 * @property float $value
 * @property string|null $unit
 * @property CarbonImmutable|null $created_at
 * @property Automation $automation
 */
class AutomationReading extends Model
{
    /** @use HasFactory<AutomationReadingFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return BelongsTo<Automation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    /**
     * @return BelongsTo<AutomationRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'automation_run_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'float', 'created_at' => 'immutable_datetime'];
    }
}
