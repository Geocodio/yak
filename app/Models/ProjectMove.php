<?php

namespace App\Models;

use App\Enums\ProjectMoveCause;
use App\Enums\ProjectMoveState;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move of a thread between projects, or the question to its owner whether it may move. It holds what Undo needs.
 *
 * @property int $id
 * @property string $public_id
 * @property int $thread_id
 * @property int|null $from_project_id
 * @property int|null $to_project_id
 * @property string|null $batch the moves that one press made, which one Undo takes back
 * @property ProjectMoveCause $cause
 * @property ProjectMoveState $state
 * @property int|null $actor_user_id
 * @property string|null $issue_identifier
 * @property array{id: string, name: string, url: string|null, statusType: string|null}|null $linear_project the Linear project to use when the owner says yes and Yak has no project for it yet
 * @property bool $was_private
 * @property bool $has_created_project
 * @property array{closed_at: string, close_reason: string|null, closed_by_user_id: int|null}|null $closed_before how the project was closed before this move opened it again
 * @property CarbonImmutable $created_at
 */
class ProjectMove extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cause' => ProjectMoveCause::class,
            'state' => ProjectMoveState::class,
            'linear_project' => 'array',
            'closed_before' => 'array',
            'was_private' => 'boolean',
            'has_created_project' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function fromProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'from_project_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function toProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'to_project_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
