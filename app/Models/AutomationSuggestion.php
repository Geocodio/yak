<?php

namespace App\Models;

use App\Enums\AutomationSuggestionState;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationSuggestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change that a run proposes to its own card. A person accepts or dismisses it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $automation_id
 * @property int|null $automation_run_id
 * @property string $setting
 * @property mixed $from
 * @property mixed $to
 * @property string $why
 * @property string|null $evidence
 * @property AutomationSuggestionState $state
 * @property int|null $decided_by_user_id
 * @property string|null $dismiss_reason
 * @property CarbonImmutable|null $decided_at
 * @property Automation $automation
 */
class AutomationSuggestion extends Model
{
    /** @use HasFactory<AutomationSuggestionFactory> */
    use HasFactory, HasPublicId;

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
        return ['from' => 'array', 'to' => 'array', 'state' => AutomationSuggestionState::class, 'decided_at' => 'immutable_datetime'];
    }
}
