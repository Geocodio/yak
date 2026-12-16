<?php

namespace App\Models;

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Models\Concerns\RecordsThreadStates;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadDecisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request that cannot be done together with another person's work, held on a card until someone in the thread
 * decides. The held request is one waiting message; answering moves it to the front of the queue.
 *
 * @phpstan-type DecisionCard array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn', choice: 'first'|'second'|'both', pick: 'a'|'b'|null, decidedBy: string, firstName: string, firstUserId: ?int, firstText: string, secondName: string, secondUserId: ?int, fileName: ?string, variantA: ?string, variantB: ?string, kind?: 'choice', titles?: array{a: string, b: string}}
 * @phpstan-type ChoiceOptions array{question: string, a: array{title: string, path: string}, b: array{title: string, path: string}}
 *
 * @property int $id
 * @property int $thread_id
 * @property int|null $raised_by_user_id
 * @property string|null $raised_by_name
 * @property int|null $task_run_id
 * @property int|null $first_task_run_id
 * @property int|null $first_user_id
 * @property string $first_name
 * @property string $first_text
 * @property bool $first_is_done
 * @property int|null $second_user_id
 * @property string $second_name
 * @property string|null $second_source
 * @property string $second_text
 * @property int|null $pending_steering_message_id
 * @property string $reason
 * @property 'conflict'|'choice' $kind
 * @property ChoiceOptions|null $choice_options
 * @property 'code'|'shared_file' $output_kind
 * @property int|null $artifact_id
 * @property int|null $artifact_version
 * @property DecisionState $state
 * @property DecisionChoice|null $choice
 * @property int|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property array<string, 'a'|'b'>|null $preferences
 * @property DecisionPick|null $pick
 * @property string|null $mix_text
 * @property int|null $picked_by_user_id
 * @property CarbonImmutable|null $picked_at
 * @property int|null $withdrawn_by_user_id
 * @property CarbonImmutable|null $withdrawn_at
 * @property int|null $event_sequence
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ThreadDecision extends Model
{
    /** @use HasFactory<ThreadDecisionFactory> */
    use HasFactory;

    use RecordsThreadStates;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => DecisionState::class,
            'choice' => DecisionChoice::class,
            'pick' => DecisionPick::class,
            'preferences' => 'array',
            'choice_options' => 'array',
            'first_is_done' => 'boolean',
            'decided_at' => 'immutable_datetime',
            'picked_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }

    /**
     * The title of a page of a choice, or null for the variants of a clash, which are known by the people they are for.
     */
    public function titleOf(DecisionPick $side): ?string
    {
        return $this->kind === 'choice' ? $this->choice_options[$side->value]['title'] ?? null : null;
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by_user_id');
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function firstRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class, 'first_task_run_id');
    }

    /**
     * @return BelongsTo<PendingSteeringMessage, $this>
     */
    public function heldRequest(): BelongsTo
    {
        return $this->belongsTo(PendingSteeringMessage::class, 'pending_steering_message_id');
    }

    /**
     * @return BelongsTo<Artifact, $this>
     */
    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }
}
