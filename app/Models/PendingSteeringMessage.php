<?php

namespace App\Models;

use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Facades\Telemetry;
use App\Jobs\Concerns\StartsThreadTurns;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Services\Stacks\StackText;
use App\Services\TaskLogger;
use App\Services\ThreadBuilder;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Notes\NoteSetText;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\SpeakerLine;
use App\Services\Threads\ThreadShowChanged;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property SteeringMode $mode
 * @property string|null $send_key
 * @property string|null $held_job
 * @property list<int>|null $answers_hold_ids
 * @property string|null $effort
 * @property CarbonImmutable|null $absorbed_at When Claude read the message.
 * @property string|null $intent The intent of the turn this request starts, so an answer to a recording's question continues the recording.
 * @property array<string, mixed>|null $review_feedback
 * @property array<string, mixed>|null $answered_questions
 * @property array<string, mixed>|null $channel_card
 * @property array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null $note_set The notes of a note set, frozen when it was sent.
 * @property array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn'|'withdrawn', choice: 'first'|'second'|'both', pick: 'a'|'b'|null, decidedBy: string, firstName: string, firstUserId: ?int, firstText: string, secondName: string, secondUserId: ?int, fileName: ?string, variantA: ?string, variantB: ?string}|null $decision The decision card the request waited on, frozen when the team answered.
 */
class PendingSteeringMessage extends Model
{
    /** Sources whose text belongs to the channel it came from. */
    public const array CHANNEL_SOURCES = ['slack', 'linear', 'github_review', 'ci'];

    /** Sources Yak writes itself (its own notes and CI hand-offs): never a person's request. */
    public const array YAK_SOURCES = ['system', 'ci'];

    /** A report or message between threads of a stack: a request of the person who asked, shown as `stack.message` lines. */
    public const string STACK_SOURCE = 'stack';

    /** The request of an automation run: it carries the person the automation acts for, who did not write it. */
    public const string AUTOMATION_SOURCE = 'automation';

    /** A message or answer that Claude wrote in one thread for another. It is for a person, who did not write it, so it never counts as theirs. */
    public const string AGENT_SOURCE = 'agent';

    /** Text that Yak writes and that runs in the name of a person. A page shows the line that says what it is. */
    public const array NAMED_SOURCES = [self::STACK_SOURCE, self::AUTOMATION_SOURCE];

    /** Every source whose text Yak writes: it is never shown as the words of a person. */
    public const array INTERNAL_SOURCES = [...self::YAK_SOURCES, ...self::NAMED_SOURCES, self::AGENT_SOURCE];

    /** Sources whose queued messages run as their own follow-up task. */
    public const array FOLLOW_UP_TASK_SOURCES = ['slack', 'linear', 'github_review'];

    /** Queued on a task chain from a channel: runs as its own follow-up task. */
    public const string STARTS_AS_FOLLOW_UP_TASK = 'follow_up_task';

    /** A start a held step blocked: its job runs again once the queue reaches it, after the answer. */
    public const string HELD_START_SOURCE = 'held_start';

    /** A pull request comment on a thread: runs as a repository event turn. */
    public const string STARTS_AS_REPOSITORY_EVENT = 'repository_event';

    protected $fillable = ['root_task_id', 'text', 'source', 'mode', 'reviewer_login', 'author_name', 'author_user_id', 'uuid', 'model', 'effort', 'delivered_at', 'absorbed_at', 'send_key', 'review_feedback', 'channel_card', 'answered_questions', 'position', 'starts_as', 'note_set', 'decision', 'joins_task_run_id', 'intent', 'answers_hold_ids'];

    /**
     * A waiting message shows in the thread page's list, so an open page reloads when one is queued, changed or removed.
     */
    protected static function booted(): void
    {
        $publish = fn (self $message) => self::publishChange($message->root_task_id);

        static::created($publish);
        static::updated($publish);
        static::deleted($publish);
    }

    public static function publishChange(int $rootTaskId): void
    {
        ThreadShowChanged::publish(DB::table('tasks')->where('id', $rootTaskId)->value('thread_id'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => SteeringMode::class,
            'delivered_at' => 'datetime',
            'absorbed_at' => 'datetime',
            'review_feedback' => 'array',
            'channel_card' => 'array',
            'answered_questions' => 'array',
            'note_set' => 'array',
            'decision' => 'array',
            'answers_hold_ids' => 'array',
        ];
    }

    /**
     * Files attached to the message; they move to the follow-up run when
     * the queue flushes.
     *
     * @return HasMany<TaskAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class)->orderBy('id');
    }

    /**
     * `$reviewerLogin` is set for messages that came from a GitHub review,
     * so the follow-up that eventually flushes them can re-request review.
     * `$reviewFeedback` is the review as structured data, which the thread shows.
     *
     * @param  array<string, mixed>|null  $reviewFeedback
     * @param  array<string, mixed>|null  $channelCard  where a Slack or Linear message came from, which the thread shows as a card
     * @param  array<string, mixed>|null  $answeredQuestions  the questions Claude asked and the answers, which the thread shows as a card
     */
    public static function queueFor(
        YakTask $task,
        string $text,
        string $source,
        ?string $reviewerLogin = null,
        SteeringMode $mode = SteeringMode::Queue,
        ?string $authorName = null,
        ?int $authorUserId = null,
        ?array $reviewFeedback = null,
        ?array $channelCard = null,
        ?array $answeredQuestions = null,
    ): self {
        $root = $task->rootTask();

        Telemetry::feature('steering', ['status' => $task->status->value, 'mode' => $mode->value], task: $task, source: $source);

        return self::create([
            'root_task_id' => $root->id,
            'text' => $text,
            'source' => $source,
            'mode' => $mode,
            'reviewer_login' => $reviewerLogin,
            'author_name' => $authorName,
            'author_user_id' => $authorUserId,
            'review_feedback' => $reviewFeedback,
            'channel_card' => $channelCard,
            'answered_questions' => $answeredQuestions,
            'starts_as' => in_array($source, self::FOLLOW_UP_TASK_SOURCES, true) ? self::STARTS_AS_FOLLOW_UP_TASK : null,
        ]);
    }

    /**
     * Messages still waiting on the task's conversation, oldest first.
     *
     * @return Collection<int, self>
     */
    public static function waitingFor(YakTask $task): Collection
    {
        return self::where('root_task_id', $task->rootTask()->id)->with('attachments')->orderBy('id')->get();
    }

    /**
     * Messages steered at the task's conversation that the running agent
     * has not been given yet, with their attachments, oldest first.
     *
     * @return Collection<int, self>
     */
    public static function steeredFor(YakTask $task): Collection
    {
        return self::where('root_task_id', $task->rootTask()->id)
            ->where('mode', SteeringMode::Steer)
            ->with('attachments')
            ->orderBy('id')
            ->get();
    }

    /**
     * Hand the given steered messages to the running agent through `$send`,
     * oldest first, holding their rows locked so they cannot be withdrawn or
     * switched mid-way. Only once `$send` reports success is a message
     * recorded in the thread as the person's message, its files moved onto
     * `$task`, and its row deleted. The first failure stops the rest, which
     * keep waiting. A message removed or switched back to queued since it
     * was read is skipped. Returns how many were handed over.
     *
     * @param  Collection<int, self>  $messages
     * @param  Closure(self): bool  $send
     */
    public static function deliverSteeredFor(YakTask $task, Collection $messages, Closure $send): int
    {
        if ($messages->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($task, $messages, $send): int {
            $locked = self::whereIn('id', $messages->pluck('id'))
                ->where('mode', SteeringMode::Steer)
                ->lockForUpdate()
                ->with('attachments')
                ->orderBy('id')
                ->get();

            $delivered = 0;

            foreach ($locked as $message) {
                if (! $send($message)) {
                    break;
                }

                TaskAttachment::where('pending_steering_message_id', $message->id)->update([
                    'yak_task_id' => $task->id,
                    'pending_steering_message_id' => null,
                    'context' => TaskAttachment::CONTEXT_STEERING,
                ]);

                $message->delete();

                TaskLogger::info($task, ThreadBuilder::STEERING_MESSAGE_LOG, [
                    'reply' => $message->text,
                    'author' => $message->author_name,
                    'source' => $message->source,
                    'attachment_ids' => $message->attachments->pluck('id')->all(),
                ]);

                $delivered++;
            }

            return $delivered;
        });
    }

    /**
     * Whether the message answers held steps: the answer that closed them bound itself to them.
     */
    public function isHoldAnswer(): bool
    {
        return $this->answers_hold_ids !== null && $this->answers_hold_ids !== [];
    }

    /**
     * Whether the message tells Claude that a person took an allowance back.
     */
    public function takesAllowanceBack(): bool
    {
        return $this->intent === HoldAnswerers::NARROWING_INTENT;
    }

    /**
     * The jobs whose start a held step can park, and what their serialized form holds.
     */
    public const array HELD_JOB_CLASSES = [
        RunYakJob::class, RetryYakJob::class, RunFollowUpJob::class, ResearchYakJob::class, ResearchFollowUpJob::class,
        RetryRepositoryCiJob::class, StartRepositoryTurnJob::class, FixMergeConflictsJob::class, ModelIdentifier::class, CarbonImmutable::class, Carbon::class,
    ];

    /**
     * The parked job, restored only as one of the classes that can be parked; anything else reads as null.
     */
    public function heldJob(): ?object
    {
        try {
            $job = $this->held_job === null ? false : @unserialize($this->held_job, ['allowed_classes' => self::HELD_JOB_CLASSES]);
        } catch (Throwable) {
            // A record the job names is gone.
            return null;
        }

        return is_object($job) && ! $job instanceof \__PHP_Incomplete_Class && in_array($job::class, self::HELD_JOB_CLASSES, true) ? $job : null;
    }

    /**
     * A parked job that can no longer be restored never runs, so its task must not wait for it: it fails, and a person
     * can retry it. The task is read from the text of the job, because the job itself cannot be.
     */
    public function failLostHeldTask(): void
    {
        $isNamed = preg_match('/"' . preg_quote(YakTask::class, '/') . '";s:2:"id";i:(\d+);/', (string) $this->held_job, $matches) === 1;
        $task = $isNamed ? YakTask::query()->find((int) $matches[1]) : null;

        if (in_array($task?->status, [TaskStatus::Pending, TaskStatus::Retrying], true)) {
            $task->update(['status' => TaskStatus::Failed, 'error_log' => 'Yak could not start this work again after the held step was answered. Retry it.', 'completed_at' => now()]);
        }
    }

    /**
     * A job's start that a held step parked, given up: its task stops waiting. A retry goes back to failed, so it can
     * be retried again; any other task is cancelled. A fix of merge conflicts is no longer waited for.
     */
    public function releaseHeldTask(): void
    {
        $job = $this->heldJob();

        if ($job instanceof FixMergeConflictsJob) {
            $job->failed(null);

            return;
        }

        $task = is_object($job) && in_array(StartsThreadTurns::class, class_uses_recursive($job), true) && property_exists($job, 'task') ? $job->task : null;

        if (! $task instanceof YakTask) {
            return;
        }

        $task->refresh();

        if ($task->status === TaskStatus::Retrying) {
            $task->update(['status' => TaskStatus::Failed]);
        } elseif ($task->status === TaskStatus::Pending) {
            $task->update(['status' => TaskStatus::Cancelled, 'completed_at' => now()]);
        }
    }

    /**
     * Whether the message can be handed to the running agent. A GitHub
     * review has to wait for the follow-up, which re-requests the review.
     */
    public function canSteer(): bool
    {
        return $this->reviewer_login === null && $this->note_set === null && $this->held_job === null && ! $this->isWrittenInAPersonsName();
    }

    /**
     * A report or message between threads of a stack. Nobody removes it.
     */
    public function isStackReport(): bool
    {
        return $this->source === self::STACK_SOURCE;
    }

    /**
     * Yak wrote the text, so nobody edits it or steers it.
     */
    public function isWrittenInAPersonsName(): bool
    {
        return in_array($this->source, self::NAMED_SOURCES, true);
    }

    /**
     * Whether a person can hold it for a decision: only words that somebody wrote to Yak, not notes, a command, Yak's own text or
     * an allowance taken back, which must reach Claude.
     */
    public function canBeHeld(): bool
    {
        return ! $this->takesAllowanceBack() && $this->note_set === null && $this->starts_as === null && $this->held_job === null && ! in_array($this->source, self::INTERNAL_SOURCES, true);
    }

    /**
     * The text a page may show: what a person wrote, or the line that says what Yak's own text is.
     */
    public function shownText(): string
    {
        return $this->isWrittenInAPersonsName() ? StackText::line((string) $this->text) : (string) $this->text;
    }

    /**
     * Only the signed-in person who wrote a message can change its text, and not for a message from a channel: the
     * text of a Slack, Linear or GitHub reply belongs to its channel, whoever it maps to. A request that carries a
     * decision card is fixed: the team decided on the text the card showed. So is an answer to questions: its card shows it.
     * Nobody edits the message that takes an allowance back.
     */
    public function canEditTextBy(?User $user): bool
    {
        return $user !== null && ! $this->takesAllowanceBack() && $this->held_job === null && ! $this->isWrittenInAPersonsName() && $this->decision === null && ! in_array($this->source, self::CHANNEL_SOURCES, true) && $this->author_user_id !== null && $this->reviewer_login === null && $this->note_set === null && $this->answered_questions === null && $this->author_user_id === $user->id;
    }

    /**
     * Messages the agent has not read: no turn message in the started or completed state references them.
     *
     * @param  Builder<PendingSteeringMessage>  $query
     */
    public function scopeUnread(Builder $query): void
    {
        $query->whereNotExists(fn ($read) => $read->from('thread_turn_messages')
            ->whereColumn('thread_turn_messages.pending_steering_message_id', 'pending_steering_messages.id')
            ->whereIn('thread_turn_messages.state', [TurnMessageState::Started->value, TurnMessageState::Completed->value]));
    }

    /**
     * A waiting request: a message queued behind the running turn that the agent has not read and that Yak did not
     * write itself. Each runs as its own turn, under its own sender.
     *
     * @param  Builder<PendingSteeringMessage>  $query
     */
    public function scopeQueuedRequests(Builder $query): void
    {
        $query->where('mode', SteeringMode::Queue)->whereNotIn('source', self::YAK_SOURCES)->unread();
    }

    /**
     * Queue order: by position where one was written, else by arrival.
     *
     * @param  Builder<PendingSteeringMessage>  $query
     */
    public function scopeInQueueOrder(Builder $query): void
    {
        $query->orderByRaw('coalesce(position, id)')->orderBy('id');
    }

    /**
     * The thread's waiting requests in queue order. Matches nothing for a thread without a task.
     *
     * @return Builder<PendingSteeringMessage>
     */
    public static function queuedRequestsFor(Thread $thread): Builder
    {
        return self::query()->where('root_task_id', $thread->messagesRootTaskOrNull()?->id)->queuedRequests()->notContinuedFrom($thread)->inQueueOrder();
    }

    /**
     * Leaves out a thread that a later thread continues: `/clear` carries the waiting messages to the new thread,
     * which is the only one that lists and runs them.
     *
     * @param  Builder<PendingSteeringMessage>  $query
     */
    public function scopeNotContinuedFrom(Builder $query, Thread $thread): void
    {
        $query->whereNotExists(fn ($continued) => $continued->from('threads')->where('continued_from_thread_id', $thread->id));
    }

    /**
     * The request that runs next.
     */
    public static function nextRequestFor(Thread $thread): ?self
    {
        // A taken-back allowance, then an answer to a held step that had to wait, go before every other request.
        // The allowance only while it can start: behind the gate it needs an author who may still answer.
        $isGateClosed = StepHold::gateClosedFor($thread->id);

        return self::queuedRequestsFor($thread)->where('intent', HoldAnswerers::NARROWING_INTENT)->get()
            ->first(fn (self $request): bool => ! $isGateClosed || HoldAnswerers::narrowsPermission($thread, $request->intent, $request->author_user_id))
            ?? self::queuedRequestsFor($thread)->whereNotNull('answers_hold_ids')->first()
            ?? self::queuedRequestsFor($thread)->first();
    }

    /**
     * The waiting request that builds the two variants of a shared file: its decision card has the role `both`. It
     * starts although the queue is paused for that decision. One query, asked only while a decision holds the queue.
     */
    public static function decisionBuildFor(Thread $thread): ?self
    {
        return self::queuedRequestsFor($thread)->whereNotNull('decision')->get()->first(fn (self $row): bool => ($row->decision['role'] ?? null) === 'both');
    }

    /**
     * Whether a request waits behind the thread's running turn: a request exists, the task takes code requests and
     * the queue is not paused, so the turn hands over after its short settle time. Two queries, run on every tick of
     * a running turn.
     */
    public static function hasQueuedRequestFor(Thread $thread, YakTask $task): bool
    {
        if ($task->answer_only || $thread->queue_paused_reason !== null) {
            return false;
        }

        return self::queuedRequestsFor($thread)->reorder()->exists();
    }

    /**
     * Yak's own unread notes (`system`, `ci`) on the task's conversation, with their files, oldest first. They ride
     * along with whatever turn starts next. An answer-only task takes none.
     *
     * @return Collection<int, self>
     */
    public static function yakNotesFor(YakTask $task): Collection
    {
        if ($task->answer_only) {
            return new Collection;
        }

        // While a step is held only a hold answer reaches the agent; Yak's notes wait for the answer.
        if (StepHold::gateClosedFor($task->thread_id)) {
            return new Collection;
        }

        return self::where('root_task_id', $task->rootTask()->id)
            ->whereIn('source', self::YAK_SOURCES)
            ->unread()
            ->with('attachments')
            ->orderBy('id')
            ->get();
    }

    /**
     * The waiting messages that take an allowance back. They go along with whatever turn starts next, a turn that a job
     * starts included, so Claude never works on with an allowance that has ended.
     *
     * @return Collection<int, self>
     */
    public static function takenBackAllowancesFor(Thread $thread, ?int $exceptId = null): Collection
    {
        return self::queuedRequestsFor($thread)->where('intent', HoldAnswerers::NARROWING_INTENT)->whereKeyNot($exceptId ?? 0)->with('attachments')->lockForUpdate()->get();
    }

    /**
     * Withdraw the message before Yak sees it, deleting its files too. A file of a pinned note goes back to its note,
     * which can be sent again. A message that takes an allowance back stays: nothing else tells Claude, and it goes
     * along with the next turn.
     */
    public function withdraw(): void
    {
        if ($this->takesAllowanceBack()) {
            return;
        }

        $this->attachments->each(fn (TaskAttachment $attachment) => $attachment->getAttribute('thread_note_id') === null
            ? $attachment->delete()
            : $attachment->forceFill(['context' => TaskAttachment::CONTEXT_NOTE, 'pending_steering_message_id' => null, 'reference' => null])->save());
        $this->delete();
    }

    /**
     * The undelivered replies queued on the task's conversation, oldest first, with their files. A message the
     * agent already read stays as history and is not taken; one whose turn ended before the agent read it is.
     *
     * @return Collection<int, self>
     */
    public static function takeableFor(YakTask $task): Collection
    {
        // An answer-only run never changes code, so queued change requests wait for a code run.
        if ($task->answer_only) {
            return new Collection;
        }

        return self::where('root_task_id', $task->rootTask()->id)
            ->unread()
            ->with('attachments')
            ->orderBy('id')
            ->get();
    }

    /**
     * Take Yak's own unread notes on the task's conversation, plus `$withNote` when it still waits, and render them
     * as markdown, deleting the rows. Their files move onto `$task`, whose run now carries them, so the agent still
     * gets them. With `$run`, the taken messages that a person wrote or a channel sent also become messages of that
     * run ({@see drain()}). Every other waiting request stays queued. Returns null when nothing was taken.
     */
    public static function drainFor(YakTask $task, ?self $withNote = null, ?TaskRun $run = null): ?string
    {
        $messages = self::yakNotesFor($task);

        if ($withNote !== null && ! $task->answer_only && ! StepHold::gateClosedFor($task->thread_id, $withNote->isHoldAnswer() ? $withNote->uuid : null)) {
            $note = self::query()->whereKey($withNote->id)->unread()->with('attachments')->first();

            if ($note !== null) {
                $messages = $messages->push($note)->sortBy('id')->values();
            }
        }

        if ($messages->isEmpty()) {
            return null;
        }

        self::drain($task, $messages, $run);

        return self::render($messages);
    }

    /**
     * Delete the given messages and move their files onto `$task`. With `$run`, each message that a person wrote or
     * a channel sent also becomes a message of that run, in the order it was queued, so the conversation shows what
     * Yak was told and by whom. Yak's own notes (source `system`) are not shown.
     *
     * @param  Collection<int, self>  $messages
     */
    public static function drain(YakTask $task, Collection $messages, ?TaskRun $run = null): void
    {
        DB::transaction(fn () => self::drainLocked($task, $messages, $run));

        // The task's own thread: after `/clear` it is not the thread of the conversation's root.
        if ($task->thread_id === null) {
            self::publishChange($task->rootTask()->id);
        } else {
            ThreadShowChanged::publish($task->thread_id);
        }
    }

    /**
     * @param  Collection<int, self>  $messages
     */
    private static function drainLocked(YakTask $task, Collection $messages, ?TaskRun $run): void
    {
        TaskAttachment::whereIn('pending_steering_message_id', $messages->pluck('id'))->update([
            'yak_task_id' => $task->id,
            'pending_steering_message_id' => null,
            'context' => TaskAttachment::CONTEXT_REQUEST,
        ]);

        if ($run !== null) {
            foreach ($messages->where('source', '!=', 'system') as $message) {
                $row = ThreadTurnMessage::query()->updateOrCreate(
                    ['pending_steering_message_id' => $message->id],
                    ['task_run_id' => $run->id, 'uuid' => $message->uuid ?? (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent, 'text' => $message->text, 'send_key' => $message->send_key, 'intent' => $message->intent, 'review_feedback' => $message->review_feedback, 'channel_card' => $message->channel_card, 'answered_questions' => $message->answered_questions, 'note_set' => $message->note_set, 'decision' => $message->decision, ...$message->conversationAuthor()],
                );
                $row->forceFill(['created_at' => $message->created_at])->save();

                TaskAttachment::whereIn('id', $message->attachments->pluck('id'))->update(['thread_turn_message_id' => $row->id]);
            }
        }

        self::recordDrained($messages, isFoldedWithoutRun: $run === null);
        self::whereIn('id', $messages->pluck('id'))->delete();
    }

    /**
     * Keeps a row in `drained_send_keys` for messages about to be deleted: every message with a send key, so a
     * repeat of that key is still recognised; and, when the messages are folded into a description with no turn
     * message of their own (`$isFoldedWithoutRun`), every message not from Yak itself, so the co-owner check still
     * counts its author. A message with no send key is keyed by its uuid. Call it in the transaction that deletes
     * the messages, so a message is never removed without its record.
     *
     * @param  Collection<int, self>  $messages
     */
    public static function recordDrained(Collection $messages, bool $isFoldedWithoutRun): void
    {
        $rows = $messages
            ->filter(fn (self $message): bool => $message->send_key !== null || ($isFoldedWithoutRun && ! $message->isFromYak()))
            ->map(fn (self $message): array => [
                'root_task_id' => $message->root_task_id,
                'send_key' => $message->send_key ?? $message->uuid ?? (string) Str::uuid(),
                'author_user_id' => $message->author_user_id,
                'author_name' => $message->author_name,
                'source' => $message->source,
                'message_uuid' => $message->uuid ?? (string) Str::uuid(),
                'created_at' => now(),
            ])->values()->all();

        if ($rows !== []) {
            DB::table('drained_send_keys')->insert($rows);
        }
    }

    /**
     * What the conversation keeps of the message once this row is deleted: where it came from and who wrote it.
     *
     * @return array{source: ?string, author_name: ?string, author_user_id: ?int}
     */
    public function conversationAuthor(): array
    {
        return [
            'source' => $this->source,
            'author_name' => ($this->author_user_id === null ? null : User::query()->whereKey($this->author_user_id)->value('name')) ?? $this->author_name,
            'author_user_id' => $this->author_user_id,
        ];
    }

    /**
     * The plain list for a stored description that people read: a bullet per message. A GitHub review's formatted
     * text (quoted summary, "Inline comments:", fenced hunks) breaks a bullet item, so it gets its own paragraph.
     *
     * @param  Collection<int, PendingSteeringMessage>  $messages
     */
    public static function render(Collection $messages): string
    {
        return $messages
            ->map(fn (PendingSteeringMessage $message): string => $message->source === 'github_review'
                ? "\n" . $message->text . "\n"
                : '- ' . $message->text)
            ->implode("\n");
    }

    /**
     * The text for Claude's prompt in a thread turn. Each message from a person or a channel starts with the line naming its sender, followed by its text as
     * written, so a GitHub review's formatted text (quoted summary, "Inline comments:", fenced hunks) stays intact.
     * Yak's own notes (source `system`) stay bullets. A message that starts with one of the thread's slash commands
     * is left bare, because the wrapper in front of it would stop Claude seeing the slash. Senders are looked up once.
     *
     * @param  Collection<int, PendingSteeringMessage>  $messages
     */
    public static function renderForTurn(Collection $messages, ?Thread $thread = null): string
    {
        $names = User::query()->whereKey($messages->pluck('author_user_id')->filter()->unique()->all())->pluck('name', 'id');

        return $messages
            ->map(function (PendingSteeringMessage $message) use ($names, $thread): string {
                $text = $message->forTurn($thread, $names[$message->author_user_id] ?? null);

                return $message->isFromYak() ? '- ' . $text : $text;
            })
            ->implode("\n\n");
    }

    /**
     * Whether Yak itself wrote the text (its own notes and CI results): it carries no person.
     */
    public function isFromYak(): bool
    {
        return in_array($this->source, self::YAK_SOURCES, true);
    }

    /**
     * Puts the request a turn was already running back in the queue as one waiting message, so a decision can hold it.
     * It runs as a thread turn when it starts again, also for a request that came from a channel.
     */
    public static function requeueForDecision(Thread $locked, ThreadTurnMessage $asked, TaskRun $run): self
    {
        $root = $locked->messagesRootTaskOrNull() ?? throw new \LogicException('The thread has no task.');

        return self::create([
            'root_task_id' => $root->id,
            'text' => (string) $asked->text,
            'source' => $asked->source ?? 'thread',
            'mode' => SteeringMode::Queue,
            'author_user_id' => $asked->author_user_id,
            'author_name' => $asked->author_name,
            'uuid' => (string) Str::uuid(),
            'model' => $run->model,
            'effort' => $run->effort,
            'send_key' => null,
            'starts_as' => null,
        ]);
    }

    /**
     * The waiting request Yak writes for a person who settles two variants: it carries the decision's card, so the turn
     * that starts it is told what the team picked. It runs as a thread turn, under the picker's name.
     *
     * @param  array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn', choice: 'first'|'second'|'both', pick: 'a'|'b'|null, decidedBy: string, firstName: string, firstUserId: ?int, firstText: string, secondName: string, secondUserId: ?int, fileName: ?string, variantA: ?string, variantB: ?string}  $card
     */
    public static function queueForDecisionPick(Thread $locked, string $text, User $picker, array $card): self
    {
        $root = $locked->messagesRootTaskOrNull() ?? throw new \LogicException('The thread has no task.');
        $latest = TaskRun::query()->where('thread_id', $locked->id)->latest('id')->first();

        return self::create([
            'root_task_id' => $root->id,
            'text' => $text,
            'source' => 'thread',
            'mode' => SteeringMode::Queue,
            'author_user_id' => $picker->id,
            'author_name' => $picker->name,
            'uuid' => (string) Str::uuid(),
            'model' => $latest?->model,
            'effort' => $latest?->effort,
            'decision' => $card,
        ]);
    }

    /**
     * The message as Claude reads it, whether it is drained into a turn or steered into a running one: the line
     * naming its sender in front of its text. A request that waited on a decision starts with the block that says what
     * the team decided. `$verifiedName` is the Yak user's name when the author has an
     * account; otherwise the stored name is marked as unverified with the message's source. Yak's own text and a
     * message that starts with one of the thread's slash commands stay bare, because the line in front of a slash
     * command would stop Claude seeing the slash.
     */
    public function forTurn(?Thread $thread, ?string $verifiedName): string
    {
        $request = $this->requestBlock($thread, $verifiedName);

        if ($this->decision === null) {
            return $request;
        }

        return SpeakerLine::wrap('decision', $this->decision['decidedBy'], DecisionText::forClaude($this->decision)) . "\n\n" . $request;
    }

    private function requestBlock(?Thread $thread, ?string $verifiedName): string
    {
        if ($this->note_set !== null) {
            return SpeakerLine::wrap('note set', $verifiedName ?? $this->author_name, NoteSetText::forClaude($this->note_set));
        }

        $text = (string) $this->text;

        if ($this->source === self::AGENT_SOURCE) {
            return SpeakerLine::fromAgent(SpeakerLine::agentSendsFor($thread, $verifiedName ?? $this->author_name), $text);
        }

        if ($this->isFromYak() || $this->isWrittenInAPersonsName() || ($thread !== null && app(SlashCommands::class)->startsWithKnownCommand($thread, $text))) {
            return SpeakerLine::neutralise($text);
        }

        return SpeakerLine::wrap(
            $this->mode === SteeringMode::Steer ? 'steer' : 'request',
            $verifiedName ?? $this->author_name,
            $text,
            $verifiedName === null ? (string) $this->source : null,
        );
    }
}
