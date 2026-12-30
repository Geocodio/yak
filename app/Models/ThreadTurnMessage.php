<?php

namespace App\Models;

use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use Database\Factories\ThreadTurnMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One UUID sent to the runner during a turn, with its lifecycle state.
 *
 * @property int $task_run_id
 * @property string $uuid
 * @property TurnMessageKind $kind
 * @property TurnMessageState $state
 * @property int|null $pending_steering_message_id
 * @property string|null $send_key
 * @property int|null $author_user_id
 * @property string|null $author_name
 * @property string|null $intent
 * @property int|null $thread_linear_issue_id The Linear ticket that Yak linked in the turn of this message, when the message asked for one.
 * @property string|null $text What the person typed, when it differs from the prompt sent to the runner.
 * @property array<string, mixed>|null $review_feedback A GitHub review as structured data, shown in place of its text.
 * @property array<string, mixed>|null $channel_card Where a Slack, Linear or email message came from, shown as a card around its text.
 * @property array<string, mixed>|null $answered_questions The questions Claude asked and the person's answers, shown as a card in place of its text.
 * @property array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null $note_set The notes of a note set, frozen when it was sent, shown as a card.
 * @property array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn', choice: 'first'|'second'|'both', pick: 'a'|'b'|null, decidedBy: string, firstName: string, firstUserId: ?int, firstText: string, secondName: string, secondUserId: ?int, fileName: ?string, variantA: ?string, variantB: ?string}|null $decision The decision card the request waited on, frozen when the team answered.
 */
class ThreadTurnMessage extends Model
{
    /** @use HasFactory<ThreadTurnMessageFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['state' => 'sent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TurnMessageKind::class,
            'state' => TurnMessageState::class,
            'review_feedback' => 'array',
            'channel_card' => 'array',
            'answered_questions' => 'array',
            'note_set' => 'array',
            'decision' => 'array',
        ];
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function taskRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * @return BelongsTo<PendingSteeringMessage, $this>
     */
    public function pendingSteeringMessage(): BelongsTo
    {
        return $this->belongsTo(PendingSteeringMessage::class);
    }

    /**
     * @return HasMany<TaskAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class);
    }
}
