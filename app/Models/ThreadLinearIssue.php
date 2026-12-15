<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadLinearIssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Linear ticket linked to a thread family. The row hangs on the root thread, so a sub-thread shares its root's tickets.
 *
 * @property int $id
 * @property int $thread_id
 * @property string $linear_issue_id
 * @property string $identifier
 * @property string $title
 * @property string $url
 * @property string|null $team_id
 * @property string|null $state_name
 * @property 'backlog'|'unstarted'|'started'|'completed'|'canceled'|'triage'|null $state_type
 * @property string|null $assignee_name
 * @property string|null $assignee_email
 * @property string|null $agent_session_id
 * @property string|null $attachment_id
 * @property 'started_thread'|'linked'|'created' $origin
 * @property 'asking'|'left'|null $check_state
 * @property int|null $linked_by_user_id
 * @property CarbonImmutable|null $refreshed_at
 */
class ThreadLinearIssue extends Model
{
    /** @use HasFactory<ThreadLinearIssueFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['refreshed_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * The thread the row hangs on. The foreign key cascades on delete, so a row always has one.
     */
    public function threadOrFail(): Thread
    {
        return $this->thread ?? throw (new ModelNotFoundException)->setModel(Thread::class, [$this->thread_id]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function linkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by_user_id');
    }
}
