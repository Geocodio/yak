<?php

namespace App\Models;

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note a person pinned to lines of a diff or a source file. A draft lives only in the browser; a stored note is
 * `Ready` until it is sent to Claude as part of a note set.
 *
 * @property int $id
 * @property int $thread_id
 * @property int|null $author_user_id
 * @property string $author_name
 * @property int $number
 * @property string $body
 * @property NoteSurface $surface
 * @property array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, linesHash: string, lines: list<string>} $anchor
 * @property NoteState $state
 * @property string|null $send_key
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $answered_at
 * @property 'done'|'not_done'|null $outcome
 * @property string|null $outcome_summary
 * @property int|null $outcome_task_run_id
 * @property int|null $event_sequence
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ThreadNote extends Model
{
    /** @use HasFactory<ThreadNoteFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anchor' => 'array',
            'surface' => NoteSurface::class,
            'state' => NoteState::class,
            'sent_at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
        ];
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
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function outcomeRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class, 'outcome_task_run_id');
    }
}
