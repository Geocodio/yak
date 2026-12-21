<?php

namespace App\Models;

use App\Enums\AutomationEffectKind;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationEffectFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a run did outside itself, in the ledger of the automation.
 *
 * @property int $id
 * @property int $automation_id
 * @property int|null $automation_run_id
 * @property AutomationEffectKind $kind
 * @property string $subject_type
 * @property string $subject_ref
 * @property array<string, mixed>|null $detail
 * @property bool $can_undo
 * @property CarbonImmutable|null $undone_at
 * @property int|null $undone_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property Automation $automation
 */
class AutomationEffect extends Model
{
    /** @use HasFactory<AutomationEffectFactory> */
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
        return ['kind' => AutomationEffectKind::class, 'detail' => 'array', 'can_undo' => 'boolean', 'undone_at' => 'immutable_datetime'];
    }
}
