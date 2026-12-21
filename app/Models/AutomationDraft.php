<?php

namespace App\Models;

use App\Enums\AutomationDraftState;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationDraftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Work that a run asks for and a person starts or skips. Not the service class of the same name that drafts a card.
 *
 * @property int $id
 * @property string $public_id
 * @property int $automation_id
 * @property int|null $automation_run_id
 * @property string $kind fix, research, mockup or other
 * @property string $title
 * @property string|null $key What makes two drafts the same work.
 * @property array<string, mixed> $payload
 * @property AutomationDraftState $state
 * @property int|null $thread_id The thread that Start made.
 * @property int|null $decided_by_user_id
 * @property string|null $skip_reason
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $decided_at
 * @property Automation $automation
 */
class AutomationDraft extends Model
{
    /** @use HasFactory<AutomationDraftFactory> */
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
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array', 'state' => AutomationDraftState::class, 'expires_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }
}
