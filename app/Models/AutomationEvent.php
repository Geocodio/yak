<?php

namespace App\Models;

use App\Enums\AutomationEventKind;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event that waits for one automation to run on it. A run takes it and deletes it.
 *
 * @property int $id
 * @property int $automation_id
 * @property AutomationEventKind $kind
 * @property string|null $repository
 * @property array<string, mixed> $payload
 * @property string $dedupe_key
 * @property int|null $origin_automation_id The automation whose work caused the event.
 * @property int $trigger_depth
 * @property list<int>|null $origin_chain Every automation the chain of work that caused the event came through.
 * @property CarbonImmutable|null $created_at
 * @property Automation $automation
 */
class AutomationEvent extends Model
{
    /** @use HasFactory<AutomationEventFactory> */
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => AutomationEventKind::class, 'payload' => 'array', 'trigger_depth' => 'integer', 'origin_chain' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
