<?php

namespace App\Models;

use App\DataTransferObjects\TaskStop;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\ReviewFailureKind;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Events\TaskStatusChanged;
use App\Jobs\CheckCiStartedJob;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\ReRequestReviewJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SummarizeTaskDescriptionJob;
use App\Models\Concerns\HasClarificationRounds;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\RecordsThreadStates;
use App\Models\Scopes\VisibleTaskScope;
use App\Observers\BuiltInRunObserver;
use App\Observers\YakTaskThreadObserver;
use App\Services\TaskDescriptionSummary;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use ArtisanBuild\FatEnums\StateMachine\ModelHasStateMachine;
use Carbon\CarbonImmutable;
use Database\Factories\YakTaskFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Cast-backed attributes are declared here because Larastan resolves casts
 * from the `$casts` property only -- it does not read the `casts()` method
 * form this model uses, so without these it infers the raw column types.
 *
 * @property string $public_id
 * @property TaskStatus $status
 * @property TaskMode $mode
 * @property StopKind|null $stop_kind
 * @property string|null $stop_summary
 * @property ReviewFailureKind|null $failure_kind why a review task failed
 * @property CarbonImmutable|null $resets_at when the usage limit that stopped a review task lifts
 * @property string|null $title
 * @property bool $targets_external_pr
 * @property bool $answer_only
 * @property bool $pushed_nothing
 * @property int $attempts
 * @property int $attempts_at_manual_retry
 * @property int|null $original_description_length characters of the description before the replies that a retry added to it; null without such replies
 * @property int $auto_recovery_count
 * @property int|null $summon_review_comment_id
 * @property string|null $summon_quote
 * @property array<string, mixed>|null $review_feedback
 * @property array<string, mixed>|null $channel_card
 * @property array<int, string>|null $clarification_options
 * @property list<array{questions: list<array<string, mixed>>, summary: string, asked_at: string, answers: array<string, array{choices: list<string>, other: string|null}>|null, note: string|null, answered_by: string|null, answered_by_user_id?: int|null, answered_at: string|null, consumed_at: string|null, live?: bool, runner_question_id?: string, tool_use_id?: string|null, park_pending?: bool, declined_at?: string, recording_intent?: string|null}>|null $clarification_rounds
 * @property array<int, mixed>|null $screenshots
 * @property CarbonImmutable|null $clarification_expires_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $dispatched_at
 * @property string|null $queue_job_uuid
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $interrupted_by_deploy_at
 * @property int $deploy_resume_count
 * @property string|null $claimed_job_class
 * @property CarbonImmutable|null $pr_merged_at
 * @property CarbonImmutable|null $previous_pr_merged_at when the pull request merged that a later push of the thread took off the task
 * @property CarbonImmutable|null $pr_closed_at
 * @property array<int, string>|null $review_replies
 * @property CarbonImmutable|null $pr_opened_at
 * @property int|null $human_commits
 * @property CarbonImmutable|null $pr_state_checked_at
 * @property string|null $responsible_name
 * @property int|null $started_by_user_id
 * @property int|null $author_user_id
 * @property int|null $tagged_co_owner_user_id
 * @property array<string, mixed>|null $early_warning
 * @property array{why: string, next: string}|null $ci_diagnosis
 * @property int|null $responsible_user_id
 * @property CarbonImmutable|null $waiting_on_default_branch_at set while the task waits for the default branch to pass the checks that fail on both
 * @property CarbonImmutable|null $senders_recorded_at set on a flushed follow-up whose folded senders were recorded in drained_send_keys
 * @property list<string>|null $default_branch_wait_checks
 * @property list<int>|null $awaited_fix_task_ids the tasks whose fixes the wait is for; it counts only while `waiting_on_default_branch_at` is set
 * @property string|null $default_branch_synced_sha the default branch head the branch was last updated from
 * @property string|null $slack_follow_up_user_id
 * @property CarbonImmutable|null $clarification_reminder_at
 * @property CarbonImmutable|null $resume_after_setup_at set when a person asks the task to continue once its repository's setup finishes
 * @property string|null $sandbox_host the server that runs the review sandbox; empty means local
 */
#[ScopedBy(VisibleTaskScope::class)]
#[ObservedBy([YakTaskThreadObserver::class, BuiltInRunObserver::class])]
class YakTask extends Model
{
    /** @use HasFactory<YakTaskFactory> */
    use HasClarificationRounds, HasFactory, HasPublicId, ModelHasStateMachine;

    use RecordsThreadStates;

    public const MAX_CLARIFICATION_ROUNDS = 3;

    /** Source of a task that carries a local machine's work onto Yak. */
    public const string SOURCE_TELEPORT = 'teleport';

    /** Source of a task that carries a sub-thread's brief. */
    public const string SOURCE_STACK = 'stack';

    /** The key in `context` that holds the internal id of the thread that started this one. */
    public const string STARTED_FROM_THREAD = 'started_from_thread_id';

    /** The key in `context` that is true when an outside text had set off the work of that thread. */
    public const string STARTED_FROM_OUTSIDE_TEXT = 'started_from_outside_text';

    /** The bytes a text column holds in MariaDB. */
    private const int ERROR_LOG_BYTES = 65_535;

    protected $table = 'tasks';

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'mode' => 'fix',
        'visual' => 'none',
        'attempts' => 0,
        'attempts_at_manual_retry' => 0,
        'auto_recovery_count' => 0,
        'cost_usd' => 0,
        'duration_ms' => 0,
        'num_turns' => 0,
    ];

    /** @var array<int, string> */
    protected array $state_machines = [
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'mode' => TaskMode::class,
            'stop_kind' => StopKind::class,
            'targets_external_pr' => 'boolean',
            'answer_only' => 'boolean',
            'pushed_nothing' => 'boolean',
            'clarification_options' => 'json',
            'clarification_rounds' => 'json',
            're_request_review_from' => 'array',
            'review_replies' => 'array',
            'review_feedback' => 'array',
            'channel_card' => 'array',
            'clarification_expires_at' => 'datetime',
            'clarification_reminder_at' => 'datetime',
            'screenshots' => 'json',
            'early_warning' => 'array',
            'ci_diagnosis' => 'array',
            'waiting_on_default_branch_at' => 'datetime',
            'senders_recorded_at' => 'datetime',
            'default_branch_wait_checks' => 'array',
            'awaited_fix_task_ids' => 'array',
            'cost_usd' => 'decimal:4',
            'started_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
            'interrupted_by_deploy_at' => 'datetime',
            'pr_merged_at' => 'datetime',
            'previous_pr_merged_at' => 'datetime',
            'pr_closed_at' => 'datetime',
            'pr_opened_at' => 'datetime',
            'pr_state_checked_at' => 'datetime',
            'resume_after_setup_at' => 'datetime',
            'failure_kind' => ReviewFailureKind::class,
            'resets_at' => 'datetime',
        ];
    }

    /**
     * An error can quote a whole SQL statement. It is cut to fit, so recording a failure never fails itself.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function errorLog(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null ? null : mb_strcut($value, 0, self::ERROR_LOG_BYTES));
    }

    public function isTeleport(): bool
    {
        return $this->source === self::SOURCE_TELEPORT;
    }

    /**
     * Records why the task stopped: the plain-words summary for its starter
     * and the technical detail for the error log.
     */
    public function recordStop(TaskStop $stop): void
    {
        $this->stop_kind = $stop->kind;
        $this->stop_summary = $stop->summary;
        $this->error_log = $stop->detail;
        $this->save();
    }

    protected static function booted(): void
    {
        static::updating(function (YakTask $task): void {
            if ($task->isDirty('status') && $task->status === TaskStatus::Retrying && ! $task->isDirty('ci_diagnosis')) {
                $task->ci_diagnosis = null;
            }

            if ($task->isDirty('status') && ! in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired], true)) {
                $task->stop_kind = null;
                $task->stop_summary = null;
                $task->failure_kind = null;
                $task->resets_at = null;
            }
        });

        static::created(function (YakTask $task): void {
            if (mb_strlen((string) $task->description) > TaskDescriptionSummary::THRESHOLD) {
                SummarizeTaskDescriptionJob::dispatch($task);
            }
        });

        static::saved(function (YakTask $task): void {
            if ($task->mode === TaskMode::Review && $task->pr_url !== null && ($task->wasRecentlyCreated || $task->wasChanged(['status', 'failure_kind', 'resets_at', 'stop_summary']))) {
                ThreadPageRevision::bumpForPullRequest($task->pr_url);
            }
        });

        static::updated(function (YakTask $task): void {
            if ($task->wasChanged(['early_warning', 'tagged_co_owner_user_id', 'stop_kind', 'stop_summary', 'resume_after_setup_at'])) {
                ThreadShowChanged::publish($task->thread_id);
            }

            if ($task->wasChanged('status')) {
                $original = $task->getOriginal('status');

                TaskStatusChanged::dispatch(
                    $task,
                    $original instanceof TaskStatus ? $original : TaskStatus::tryFrom((string) $original),
                    $task->status,
                );
            }

            if ($task->wasChanged('status') && $task->status === TaskStatus::AwaitingCi) {
                CheckCiStartedJob::dispatchIfGitHubActions($task);
            }

            if ($task->wasChanged('status') && $task->status === TaskStatus::Success) {
                FlushSteeringMessagesJob::dispatchIfQueued($task);
            }

            if ($task->wasChanged('status') && $task->status === TaskStatus::Success && ! empty($task->re_request_review_from)) {
                ReRequestReviewJob::dispatch($task)->afterCommit();
            }
        });
    }

    /**
     * Drops only the visibility scope, for internal code that must see hidden rows.
     *
     * @param  Builder<covariant YakTask>  $query
     * @return Builder<covariant YakTask>
     */
    public function scopeWithoutVisibilityScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(VisibleTaskScope::class);
    }

    /**
     * Failed tasks Yak stopped itself that nobody has had to unstick: no pull
     * request, own branch, inside the recovery window, automatic budget left.
     * A failed turn of a sub-thread has its own tries (ChildOutcomeRecorder), and
     * after them a person decides, so such a task stays out.
     *
     * @param  Builder<covariant YakTask>  $query
     * @return Builder<covariant YakTask>
     */
    public function scopeRecoverableAfterYakStop(Builder $query): Builder
    {
        return $query
            ->where('status', TaskStatus::Failed)
            ->where('stop_kind', StopKind::YakStopped)
            ->where('mode', TaskMode::Fix)
            ->where('targets_external_pr', false)
            ->whereNull('pr_url')
            ->whereDoesntHave('thread', fn (Builder $thread) => $thread->withoutGlobalScopes()->whereNotNull('parent_thread_id')->whereNull('taken_over_at'))
            ->where('auto_recovery_count', '<', (int) config('yak.self_recovery.max_attempts'))
            ->whereRaw('COALESCE(completed_at, updated_at) >= ?', [now()->subHours((int) config('yak.self_recovery.window_hours'))]);
    }

    /**
     * PR-comment follow-ups Yak stopped before their turn started, inside the
     * recovery window with automatic budget left. Nothing ran, so running the
     * follow-up again loses no work.
     *
     * @param  Builder<covariant YakTask>  $query
     * @return Builder<covariant YakTask>
     */
    public function scopeFollowUpsStoppedBeforeTurn(Builder $query): Builder
    {
        return $query
            ->where('status', TaskStatus::Failed)
            ->where('stop_kind', StopKind::YakStopped)
            ->where('claimed_job_class', RunFollowUpJob::class)
            ->whereNotNull('branch_name')
            ->whereDoesntHave('runs')
            ->where('auto_recovery_count', '<', (int) config('yak.self_recovery.max_attempts'))
            ->whereRaw('COALESCE(completed_at, updated_at) >= ?', [now()->subHours((int) config('yak.self_recovery.window_hours'))]);
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class, 'repo', 'slug');
    }

    /**
     * Whom Yak asks and tells in the place of this person: the owner of the thread, once the person handed it on.
     */
    public function standInFor(?User $person): ?User
    {
        if ($person === null || $this->thread_id === null) {
            return $person;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($this->thread_id);

        return $thread?->isHandedOnBy($person->id) === true ? User::query()->find($thread->standInFor($person->id)) : $person;
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * The Yak user who wrote the message this task carries, which can be a
     * different person than the one who started the conversation.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * The Yak user who started the task. Null for sources without a Yak
     * identity (Slack, GitHub, the command line, system tasks).
     *
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    /**
     * The co-owner the requester tagged on this conversation's root task.
     *
     * @return BelongsTo<User, $this>
     */
    public function taggedCoOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tagged_co_owner_user_id');
    }

    /**
     * The Yak user who owns the outcome and picks up the PR.
     *
     * @return BelongsTo<User, $this>
     */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /**
     * Whether a red CI result still earns an agent retry.
     *
     * `attempts` counts every pass over the task's lifetime, and the dashboard
     * and review approval both read it that way. The CI-retry budget restarts
     * at each dashboard Retry, so it is measured from the count recorded then.
     * The first pass is not a correction, so `max_attempts` passes after it
     * are allowed: two corrections at the default, the same as a repository's
     * own budget in `RepositoryCiRetry`.
     */
    public function hasCiRetryLeft(): bool
    {
        return $this->attempts - $this->attempts_at_manual_retry <= (int) config('yak.max_attempts');
    }

    /**
     * @return HasMany<CoOwnerRequest, $this>
     */
    public function coOwnerRequests(): HasMany
    {
        return $this->hasMany(CoOwnerRequest::class, 'task_id');
    }

    public function openCoOwnerRequest(): ?CoOwnerRequest
    {
        return $this->coOwnerRequests()
            ->where('status', CoOwnerRequestStatus::Pending)
            ->latest('id')
            ->first();
    }

    /**
     * Whether the task was queued or claimed again since this copy of it was read, for example when a person cancelled
     * and re-ran it. The run that holds this copy must then leave the task and what belongs to it alone.
     *
     * @phpstan-impure
     */
    public function isTakenOver(): bool
    {
        return ! self::query()->withoutGlobalScopes()->whereKey($this->getKey())
            ->where('status', '!=', TaskStatus::Pending)
            ->where('started_at', $this->started_at)
            ->exists();
    }

    /**
     * @return HasMany<TaskLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(TaskLog::class, 'yak_task_id');
    }

    /**
     * @return HasMany<TaskRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(TaskRun::class, 'yak_task_id')->orderBy('started_at');
    }

    /**
     * The concrete model ID the agent ran on (e.g. `claude-opus-5-5`), taken
     * from the newest run's per-model usage. `model_used` holds the
     * configured alias (`opus`), which the CLI resolves at run time. Haiku
     * side calls also appear in the usage, so the model that wrote the most
     * output tokens is the main one.
     */
    public function resolvedModel(): ?string
    {
        $modelUsage = $this->runs()->reorder()->whereNotNull('model_usage')->latest('id')->value('model_usage');

        return self::mainModel(is_array($modelUsage) ? $modelUsage : null, $this->model_used);
    }

    /**
     * The model that wrote the most output tokens in a run's per-model usage, or the fallback without usage.
     *
     * @param  array<string, array<string, mixed>>|null  $modelUsage
     */
    public static function mainModel(?array $modelUsage, ?string $fallback): ?string
    {
        if ($modelUsage === null || $modelUsage === []) {
            return $fallback;
        }

        $outputTokensByModel = array_map(fn (array $usage): int => (int) ($usage['output'] ?? 0), $modelUsage);
        arsort($outputTokensByModel);

        return (string) array_key_first($outputTokensByModel);
    }

    /**
     * @return HasMany<Artifact, $this>
     */
    public function artifacts(): HasMany
    {
        return $this->hasMany(Artifact::class, 'yak_task_id');
    }

    /**
     * Files attached to the message that started this run.
     *
     * @return HasMany<TaskAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class, 'yak_task_id')
            ->where('context', TaskAttachment::CONTEXT_REQUEST)
            ->orderBy('id');
    }

    /**
     * Every file sent to this run: the request's plus any sent with
     * clarification replies. A run that starts a fresh session needs them
     * all, since its prompt can refer to any of them.
     *
     * @return HasMany<TaskAttachment, $this>
     */
    public function allAttachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class, 'yak_task_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }

    /**
     * @return HasMany<YakTask, $this>
     */
    public function followUps(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id')->orderBy('created_at');
    }

    /**
     * True when a PR exists and is neither merged nor closed — i.e. the
     * branch is still live and can accept follow-up commits.
     */
    public function prIsOpen(): bool
    {
        return $this->pr_url !== null
            && $this->pr_merged_at === null
            && $this->pr_closed_at === null;
    }

    /**
     * Whether a reply from the user can start a follow-up run: an open PR
     * still takes commits, a held change takes feedback, and a finished
     * research task takes a follow-up question.
     */
    public function acceptsFollowUp(): bool
    {
        return $this->prIsOpen()
            || $this->status === TaskStatus::AwaitingCoOwner
            || ($this->mode === TaskMode::Research && $this->status === TaskStatus::Success);
    }

    /**
     * The newest research report produced anywhere in this task's
     * conversation, or null when no turn produced one.
     */
    public function latestResearchArtifact(): ?Artifact
    {
        return Artifact::query()
            ->whereIn('yak_task_id', $this->conversation()->pluck('id'))
            ->researchReports()
            ->latest('id')
            ->first();
    }

    /**
     * Number of the task's PR: the PR it opened, or for a review the PR under
     * review. Review tasks record only the URL, so the number falls back to
     * the one in the URL's `/pull/<number>` segment.
     */
    public function pullRequestNumber(): ?int
    {
        if ($this->pr_number !== null) {
            return (int) $this->pr_number;
        }

        if ($this->pr_url !== null && preg_match('#/pull/(\d+)#', $this->pr_url, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Lifecycle of the task's PR: 'open', 'merged', or 'closed'. Null when
     * the task never opened a PR.
     */
    public function prState(): ?string
    {
        if ($this->pr_url === null) {
            return null;
        }

        if ($this->pr_merged_at !== null) {
            return 'merged';
        }

        if ($this->pr_closed_at !== null) {
            return 'closed';
        }

        return 'open';
    }

    /**
     * When an open question gets its reminder and when it expires, counted
     * in working days in the app time zone: Saturday and Sunday are skipped,
     * public holidays count, and the time of day is kept. Spread into the
     * create or update that parks a task in AwaitingClarification.
     *
     * Questions never expire: only a reminder is due.
     *
     * @return array{clarification_expires_at: null, clarification_reminder_at: CarbonImmutable}
     */
    public static function clarificationDeadlines(): array
    {
        $now = now()->toImmutable();

        return [
            'clarification_expires_at' => null,
            'clarification_reminder_at' => $now->addDays(3),
        ];
    }

    /**
     * Whether the task's thread continues a branch that existed before it. People push to that branch too, so Yak only
     * adds commits to it and never overwrites it.
     */
    public function buildsOnExistingBranch(): bool
    {
        // A page has the thread loaded already.
        if ($this->relationLoaded('thread') && $this->thread?->hasAttribute('builds_on_existing_branch') === true) {
            return $this->thread->builds_on_existing_branch;
        }

        return $this->thread_id !== null && Thread::query()->withoutGlobalScopes()->whereKey($this->thread_id)->where('builds_on_existing_branch', true)->exists();
    }

    /**
     * The first task of the guest thread a `/yak` summon opened on this pull
     * request, or null when Yak has no guest thread for it.
     */
    public static function guestRootForPr(string $prUrl): ?self
    {
        return self::where('pr_url', $prUrl)
            ->where('targets_external_pr', true)
            ->whereNull('parent_task_id')
            ->oldest()
            ->first();
    }

    /**
     * The root task of the conversation that owns a PR, or null when the PR is
     * not one Yak works on. Review-mode tasks share the PR URL of the human PR
     * they reviewed and must never be treated as the PR's owner. A thread that
     * a person started from the PR owns it before any earlier conversation.
     * Research only reads a PR, so it never owns one.
     */
    public static function followUpRootForPr(string $prUrl): ?self
    {
        $startedFromPullRequest = self::where('pr_url', $prUrl)
            ->whereNotIn('mode', [TaskMode::Review, TaskMode::Research])
            ->whereNull('parent_task_id')
            ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->whereNotNull('started_from_pull_request')->select('id'))
            ->latest('id')
            ->first();

        return $startedFromPullRequest ?? self::where('pr_url', $prUrl)
            ->whereNotIn('mode', [TaskMode::Review, TaskMode::Research])
            ->whereNull('parent_task_id')
            ->oldest()
            ->first()
            ?? self::where('pr_url', $prUrl)
                ->whereNotIn('mode', [TaskMode::Review, TaskMode::Research])
                ->oldest()
                ->first();
    }

    /**
     * The reference the agent puts in its commit messages. A review task's id is the pull request URL, which
     * reads as `repo#number` here; a follow-up keeps the reference of the task it continues.
     */
    public function commitReference(): string
    {
        $id = (string) $this->external_id;

        if (preg_match('#^https://github\.com/[^/]+/([^/]+)/pull/(\d+)#', $id, $match) === 1) {
            return "{$match[1]}#{$match[2]}";
        }

        return $id;
    }

    /**
     * The thread whose Claude wrote this request with `create_thread`, for the person who asked for a separate thread.
     */
    public function startedFromThreadId(): ?int
    {
        $threadId = (json_decode((string) $this->context, true) ?: [])[self::STARTED_FROM_THREAD] ?? null;

        return is_int($threadId) ? $threadId : null;
    }

    /**
     * The first task of the follow-up conversation this task belongs to,
     * found by walking up the parents (which stay loaded on each task).
     */
    public function rootTask(): self
    {
        $root = $this;
        while ($root->parent_task_id !== null && $root->parent !== null) {
            $root = $root->parent;
        }

        return $root;
    }

    /** Whether some task of the conversation has a pull request that is neither merged nor closed. */
    public function conversationHasOpenPullRequest(): bool
    {
        return $this->conversation()->contains(
            fn (self $run): bool => $run->pr_url !== null && $run->pr_closed_at === null && $run->pr_merged_at === null
        );
    }

    /**
     * The whole follow-up conversation this task belongs to: the chain's
     * root plus every descendant, ordered oldest-first. Each follow-up's
     * parent is the previous head, so the chain is walked up to the root
     * and then fully down.
     *
     * Issues one query per node in the chain; intended for short follow-up
     * chains, not large trees.
     *
     * @return Collection<int, YakTask>
     */
    public function conversation(): Collection
    {
        $root = $this->rootTask();

        /** @var Collection<int, YakTask> $chain */
        $chain = collect([$root]);

        $gather = function (YakTask $task) use (&$gather, &$chain): void {
            foreach ($task->followUps()->get() as $child) {
                $chain->push($child);
                $gather($child);
            }
        };
        $gather($root);

        return $chain->sortBy('created_at')->values();
    }

    /**
     * Whether a code run is working this task, so new feedback waits for it: the task is starting or running,
     * or a later turn of a finished thread task is under way on it (such a turn keeps the task's status).
     * A task in AwaitingCi has already pushed, so new feedback starts a follow-up on top of it.
     */
    public function isWorking(): bool
    {
        if ($this->answer_only) {
            return false;
        }

        if (in_array($this->status, [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying], true)) {
            return true;
        }

        return $this->thread_id !== null && TaskRun::query()
            ->where('yak_task_id', $this->id)
            ->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)
            ->exists();
    }

    /**
     * The newest member of a conversation that can change code. An
     * answer-only run never moves the branch, so later follow-ups continue
     * from the member before it.
     *
     * @param  Collection<int, YakTask>  $conversation  As returned by {@see self::conversation()}
     */
    public static function headOf(Collection $conversation): ?self
    {
        return $conversation->last(fn (self $member): bool => ! $member->answer_only) ?? $conversation->first();
    }

    /**
     * Whether a code-changing follow-up was created after this task in the
     * same conversation.
     */
    public function hasNewerCodeRun(): bool
    {
        $active = [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying, TaskStatus::AwaitingCi];

        return $this->conversation()->contains(fn (self $member): bool => $member->id > $this->id
            && ! $member->answer_only
            && in_array($member->status, $active, true));
    }

    /**
     * A one-line title for the task: the generated title when there is one,
     * else the description summary when it is shorter than the description's
     * first line, else that first line. Linear descriptions start with the
     * issue title.
     */
    public function headline(): string
    {
        if ($this->title !== null && $this->title !== '') {
            return $this->title;
        }

        $firstLine = Str::before((string) $this->description, "\n");
        $summary = (string) $this->description_summary;

        return $summary !== '' && strlen($summary) < strlen($firstLine) ? $summary : $firstLine;
    }

    protected function dispatchThreadStatePasses(): void
    {
        // A Yak review of a pull request belongs to no thread of its own; it moves the state of the threads that hold the pull request.
        if ($this->thread_id === null && $this->mode === TaskMode::Review && $this->pr_url !== null) {
            ThreadRepository::query()->where('pull_request_url', $this->pr_url)->pluck('thread_id')->unique()
                ->each(fn (int $threadId) => RecordThreadStatesJob::dispatchFor($threadId));

            return;
        }

        RecordThreadStatesJob::dispatchFor($this->threadIdForStates());
    }

    /**
     * @return list<string>
     */
    protected function threadStateColumns(): array
    {
        return ['status', 'early_warning', 'tagged_co_owner_user_id', 'clarification_options', 'stop_kind'];
    }
}
