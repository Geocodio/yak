<?php

namespace App\Models;

use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\RecordsThreadStates;
use Carbon\CarbonImmutable;
use Database\Factories\PublicTextCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Text that an agent wrote for a limited sub-thread. It waits here until a person has read it and pressed Send, and
 * only the text that the person sent reaches the sub-thread.
 *
 * @property int $id
 * @property string $public_id
 * @property int $root_thread_id
 * @property int $from_thread_id
 * @property int $to_thread_id
 * @property PublicTextCheckKind $kind
 * @property string $text The text that waits: what the agent wrote, or the text that a person sent and that waits again.
 * @property string|null $sent_text What the person sent.
 * @property int $revision Rises each time the waiting text is replaced, so a press can say which text the person read.
 * @property string|null $reason Why a text that a person sent waits again; the card shows it.
 * @property PublicTextCheckState $state
 * @property int|null $decided_by_user_id
 * @property array{answers: array<string, array{choices: list<string>, other: string|null}>, note: string|null}|null $answers The questions an answer check responds to, with the chosen options; the text holds the person's own words.
 * @property CarbonImmutable|null $decided_at
 * @property Carbon $created_at
 * @property CarbonImmutable|null $delivered_at When the sent text reached the sub-thread. A sent check without it is delivered by the next press or by the sweep.
 */
class PublicTextCheck extends Model
{
    /** @use HasFactory<PublicTextCheckFactory> */
    use HasFactory, HasPublicId;

    use RecordsThreadStates;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PublicTextCheckKind::class,
            'state' => PublicTextCheckState::class,
            'answers' => 'array',
            'decided_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'root_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'from_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'to_thread_id')->withoutGlobalScopes();
    }

    public function isWaiting(): bool
    {
        return $this->state === PublicTextCheckState::Waiting;
    }

    protected function threadIdForStates(): ?int
    {
        return $this->root_thread_id;
    }
}
