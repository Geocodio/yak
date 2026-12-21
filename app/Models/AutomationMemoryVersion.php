<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationMemoryVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only snapshot of what an automation wrote down for one repository.
 *
 * @property int $id
 * @property int $automation_id
 * @property string $repository
 * @property int $number
 * @property string $content
 * @property string $sha256
 * @property int|null $automation_run_id The run that saved it, when a run did.
 * @property int|null $created_by_user_id The person who saved it, when a person did.
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property Automation $automation
 */
class AutomationMemoryVersion extends Model
{
    /** @use HasFactory<AutomationMemoryVersionFactory> */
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
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['number' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
