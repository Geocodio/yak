<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An immutable snapshot of the card of an automation. Runs record which one they ran.
 *
 * @property int $id
 * @property int $automation_id
 * @property int $number
 * @property array<string, mixed> $card
 * @property string $card_hash
 * @property string $consent_hash
 * @property int|null $created_by_user_id
 * @property string|null $note
 * @property int|null $source_run_id The run whose accepted suggestion made this version.
 * @property int|null $parent_number
 * @property CarbonImmutable|null $created_at
 * @property Automation $automation
 */
class AutomationVersion extends Model
{
    /** @use HasFactory<AutomationVersionFactory> */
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
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<AutomationRun, $this>
     */
    public function sourceRun(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'source_run_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['card' => 'array', 'number' => 'integer', 'parent_number' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
