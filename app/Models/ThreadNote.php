<?php

namespace App\Models;

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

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
 * @property array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, linesHash: string, lines: list<string>}|array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}|array{app?: ?string, path: string, selector: string, tag: string, text: string, elementPath: ?string, frameWidth: int, rect: array{x: float|int, y: float|int, width: float|int, height: float|int}, screenshotAttachmentId: ?int}|array{responseId: string, requestName: string, method: string, path: string, status: ?int, codeFingerprint: ?string} $anchor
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
     * The anchor of a note on code.
     *
     * @return array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, linesHash: string, lines: list<string>}
     */
    public function codeAnchor(): array
    {
        if ($this->surface !== NoteSurface::Code || ! array_key_exists('repo', $this->anchor)) {
            throw new LogicException("Note {$this->id} is not a note on code.");
        }

        return $this->anchor;
    }

    /**
     * The anchor of a note on an element of a shared file.
     *
     * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}
     */
    public function sharedFileAnchor(): array
    {
        if ($this->surface !== NoteSurface::SharedFile || ! array_key_exists('artifactId', $this->anchor)) {
            throw new LogicException("Note {$this->id} is not a note on a shared file.");
        }

        return $this->anchor + ['elementPath' => null, 'claudeYakId' => null];
    }

    /**
     * The anchor of a note on an element of the thread's running app.
     *
     * @return array{app: ?string, path: string, selector: string, tag: string, text: string, elementPath: ?string, frameWidth: int, rect: array{x: float|int, y: float|int, width: float|int, height: float|int}, screenshotAttachmentId: ?int}
     */
    public function appAnchor(): array
    {
        if ($this->surface !== NoteSurface::App || ! array_key_exists('frameWidth', $this->anchor)) {
            throw new LogicException("Note {$this->id} is not a note on the running app.");
        }

        return $this->anchor + ['app' => null, 'elementPath' => null, 'screenshotAttachmentId' => null];
    }

    /**
     * The anchor of a note on an API response. It names the response by its public id, so the note keeps pointing at
     * its own response when newer ones arrive.
     *
     * @return array{responseId: string, requestName: string, method: string, path: string, status: ?int, codeFingerprint: ?string}
     */
    public function apiResponseAnchor(): array
    {
        if ($this->surface !== NoteSurface::ApiResponse || ! array_key_exists('responseId', $this->anchor)) {
            throw new LogicException("Note {$this->id} is not a note on an API response.");
        }

        return $this->anchor;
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
