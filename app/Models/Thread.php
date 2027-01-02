<?php

namespace App\Models;

use App\DataTransferObjects\SandboxReference;
use App\Enums\GitHubVisibility;
use App\Enums\IdeaState;
use App\Enums\QueuePauseReason;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadCloseReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\RecordsThreadStates;
use App\Models\Scopes\VisibleThreadScope;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A long-lived conversation: one sandbox, one runner and one chain of Claude
 * sessions shared by a root task and all of its follow-ups. A thread with a
 * parent is a sub-thread; its root decides who may see it.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $title
 * @property string $repo
 * @property list<array{name: string, description: string, argumentHint: ?string, kind: 'skill'|'command'}>|null $slash_commands
 * @property CarbonImmutable|null $slash_commands_captured_at
 * @property ThreadStatus $status
 * @property ThreadVisibility $visibility
 * @property ThreadKind $kind
 * @property ThreadSource $source
 * @property string|null $source_reference
 * @property string|null $source_url
 * @property string|null $starter_name
 * @property string|null $branch
 * @property string|null $effort
 * @property string|null $runner_effort
 * @property int|null $runner_claude_account_id the account the runner was started with; a thread that switched differs until its next turn
 * @property bool $fresh_session_pending
 * @property array{project?: string}|null $settings_baseline
 * @property string|null $settings_baseline_commit
 * @property list<string>|null $settings_baseline_skills
 * @property int|null $runner_holds_generation
 * @property CarbonImmutable|null $settings_changed_at
 * @property string|null $settings_baseline_content
 * @property array{project: string, content: string|null}|null $settings_accepted
 * @property array{file: string|null, content: string|null, isAbsent: bool, isTooLarge: bool, isRedacted?: bool, toolUseId: string|null, stepLabel?: string|null, isChangedInSession?: bool, threadId: int, at: string, inspection: array{variant: string, changedInCommit: array{sha: string, message: string, branch: string, url: string}|null, mainChangedIn: array{prNumber: int|null, title: string, mergedAt: string|null}|null}|null}|null $settings_stop
 * @property int $sandbox_oom_kills_seen
 * @property bool $needs_sandbox_restart
 * @property array{memory_limit: ?string, note: string, occurrence: int, stopped?: bool}|null $oom_restart
 * @property string|null $sandbox_ip
 * @property int|null $owner_user_id
 * @property list<int>|null $former_owner_ids on a main thread: who handed the family to somebody else, see standInFor()
 * @property int|null $project_id the project of a main thread; a sub-thread is in the project of its main thread
 * @property string|null $runner_project_fingerprint what the live runner knows of the project, see ProjectRules::fingerprint()
 * @property int|null $parent_thread_id
 * @property string|null $spawn_key
 * @property int|null $root_thread_id
 * @property ThreadSandboxState $sandbox_state
 * @property RunnerState $runner_state
 * @property int $runner_generation
 * @property list<string>|null $prompt_pushable_repositories repositories where the stored system prompt allows a default branch or tag push
 * @property list<string>|null $runner_pushable_repositories the same list for the prompt the live runner started with
 * @property string|null $code_fingerprint
 * @property string|null $runner_connections_fingerprint the connection tools the live runner started with, see ThreadConnections::fingerprint()
 * @property ThreadLockHolder $lock_holder
 * @property ThreadOwnerSide $owner_side
 * @property ThreadBlockReason|null $blocked_reason
 * @property string|null $last_refresh_commit
 * @property int|null $destroy_after_hours
 * @property string|null $wip_commit_sha
 * @property array{repo: string, branch: string, rescue_branch: string, remote_commit: string, at: string}|null $wip_rescue
 * @property list<array{path: string, branch: string, head_sha: string, saved_branch: string|null, is_missing?: bool, is_removed?: bool, replaced_commit?: string}>|null $moved_worktrees
 * @property int|null $created_by_user_id
 * @property int|null $connections_turned_on_by_user_id who turned connections on in a public-repo thread that was started from outside
 * @property string|null $local_repo_path
 * @property string|null $git_author_name
 * @property string|null $git_author_email
 * @property CarbonImmutable|null $sandbox_state_changed_at
 * @property CarbonImmutable|null $runner_started_at
 * @property CarbonImmutable|null $lock_acquired_at
 * @property CarbonImmutable|null $blocked_at
 * @property CarbonImmutable|null $last_activity_at
 * @property CarbonImmutable|null $last_pull_request_event_at
 * @property bool $builds_on_existing_branch the branch existed before the thread, so Yak only adds commits to it
 * @property int|null $started_from_pull_request the pull request a person started the thread from
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $reopened_by_reply_at a reply opened the merged thread again; it closes again after a quiet day
 * @property CarbonImmutable|null $shared_work_started_at
 * @property CarbonImmutable|null $first_comment_at
 * @property int $last_note_number
 * @property QueuePauseReason|null $queue_paused_reason
 * @property int|null $queue_paused_by_user_id
 * @property CarbonImmutable|null $queue_paused_at
 * @property CarbonImmutable|null $first_teleported_at
 * @property CarbonImmutable|null $waiting_for_computer_at
 * @property string|null $teleport_requested_running_turn
 * @property CarbonImmutable|null $owner_changed_at
 * @property CarbonImmutable|null $taken_over_at
 * @property int|null $taken_over_by_user_id
 * @property-read User|null $takenOverBy
 * @property CarbonImmutable|null $messages_paused_at
 * @property CarbonImmutable|null $queued_for_slot_at
 * @property CarbonImmutable|null $restore_requested_at
 * @property string|null $current_step
 * @property int $stack_alert_turn_mark
 * @property int $stack_alert_child_mark
 * @property CarbonImmutable|null $stack_stopped_at
 * @property CarbonImmutable|null $split_requested_at
 * @property CarbonImmutable|null $start_requested_at
 * @property CarbonImmutable|null $standing_instructions_delivered_at
 * @property string|null $preview_hostname
 * @property CarbonImmutable|null $preview_last_request_at
 * @property bool|null $has_preview_app Whether the last read of the checkout found a usable preview manifest; null before the first read. The sandbox can sleep longer than the cached manifest lives.
 * @property string|null $pull_request_opening_state
 * @property string|null $pull_request_opening_error
 * @property CarbonImmutable|null $pull_request_opening_at
 * @property string|null $unpushed_commits_error
 * @property string|null $sandbox_deleted_unchecked_reason
 * @property int $unpushed_commits_attempts
 * @property string|null $live_activity_channel
 * @property string|null $send_key
 * @property ThreadTitleSource $title_source
 * @property bool $opens_pull_request
 * @property CarbonImmutable|null $publish_acknowledged_at
 * @property int|null $brief_by_user_id The person who wrote the brief of a sub-thread anew; null while it has the brief it started with.
 * @property list<string>|null $brief_files Names from the shared folder of the parent that the sub-thread gets a copy of with its brief.
 * @property list<int>|null $asked_by_user_ids People who asked for the sub-thread, also after they deleted their account.
 * @property list<array{title: string, state: 'pending'|'active'|'done'}>|null $steps
 * @property string|null $remaining_work what the agent says is still to do after the open pull requests; a merge then keeps the family open. Only on the main thread
 * @property list<array{id: string, userId: ?int, runId: ?int, questions: list<array{text: string, options: list<string>}>}>|null $open_questions
 * @property int $failure_retries
 * @property CarbonImmutable|null $waiting_priority_at
 * @property CarbonImmutable|null $place_taken_at
 * @property CarbonImmutable|null $work_saved_at the last push of its work to GitHub
 * @property array<string, int>|null $left_sandbox_servers when a sandbox on a lost server was given up (Unix time), by server
 * @property CarbonImmutable|null $walkthrough_requested_at
 * @property int $walkthrough_interruptions
 * @property CarbonImmutable|null $walkthrough_filming_skipped_at A person chose screenshots without a video for the recording in progress.
 * @property CarbonImmutable|null $all_ready_notified_at
 * @property int|null $continued_from_thread_id
 * @property int|null $follows_thread_id
 * @property int|null $moved_to_thread_id The thread that the request of this one went to, when the task that holds it left.
 * @property int|null $automation_run_id
 * @property int|null $started_by_run_id The run that started this thread with `start_thread`.
 * @property string|null $automation_key What makes two threads of an automation the same work.
 * @property bool $is_automation_setup A read-only thread that proposes an automation.
 * @property int $page_revision
 * @property bool $has_public_repo_limits
 * @property bool $holds_text_of_another_thread Claude wrote its first request or a message to it in another thread outside its stack, it goes on from a thread that may hold private text, or it is or was in a project.
 * @property CarbonImmutable|null $outside_text_at When Claude last sent it a message from a thread that a text from outside had set off.
 * @property bool $is_idea
 * @property int|null $idea_thread_id the idea that this thread builds, when a person started it from the text of one
 * @property string|null $idea_request the file of that text, such as `build.md`
 * @property int|null $idea_request_version the version of that file that the thread was started with; null when nobody knows
 * @property CarbonImmutable|null $idea_let_go_at
 * @property CarbonImmutable|null $idea_rested_at since when it rests; kept after its day came until somebody opens it or writes in it
 * @property int|null $idea_rested_by_user_id
 * @property CarbonImmutable|null $idea_rests_until the day a person picked, as they see it
 * @property CarbonImmutable|null $idea_wakes_at the start of that day in the time zone of that person
 */
#[ScopedBy(VisibleThreadScope::class)]
class Thread extends Model
{
    use RecordsThreadStates;

    public const UNKNOWN_REPOSITORY = 'unknown';

    /** @use HasFactory<ThreadFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'open',
        'visibility' => 'team',
        'kind' => 'general',
        'source' => 'dashboard',
        'child_awake_limit' => 0,
        'claude_config_dir' => '/home/yak/.claude',
        'sandbox_state' => 'none',
        'runner_state' => 'none',
        'runner_generation' => 0,
        'lock_holder' => 'none',
        'owner_side' => 'yak',
        'fresh_session_pending' => false,
        'sandbox_oom_kills_seen' => 0,
        'needs_sandbox_restart' => false,
        'has_public_repo_limits' => false,
        'builds_on_existing_branch' => false,
        'holds_text_of_another_thread' => false,
        'is_idea' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ThreadStatus::class,
            'is_automation_setup' => 'boolean',
            'visibility' => ThreadVisibility::class,
            'kind' => ThreadKind::class,
            'source' => ThreadSource::class,
            'sandbox_state' => ThreadSandboxState::class,
            'runner_state' => RunnerState::class,
            'lock_holder' => ThreadLockHolder::class,
            'owner_side' => ThreadOwnerSide::class,
            'blocked_reason' => ThreadBlockReason::class,
            'queue_paused_reason' => QueuePauseReason::class,
            'queue_paused_at' => 'datetime',
            'destroy_after_hours' => 'integer',
            'last_note_number' => 'integer',
            'fresh_session_pending' => 'boolean',
            'runner_claude_account_id' => 'integer',
            'settings_baseline' => 'array',
            'settings_baseline_skills' => 'array',
            'settings_changed_at' => 'datetime',
            'settings_accepted' => 'array',
            'settings_stop' => 'array',
            'needs_sandbox_restart' => 'boolean',
            'has_public_repo_limits' => 'boolean',
            'oom_restart' => 'array',
            'prompt_pushable_repositories' => 'array',
            'runner_pushable_repositories' => 'array',
            'slash_commands' => 'array',
            'wip_rescue' => 'array',
            'moved_worktrees' => 'array',
            'slash_commands_captured_at' => 'immutable_datetime',
            'is_legacy' => 'boolean',
            'builds_on_existing_branch' => 'boolean',
            'sandbox_state_changed_at' => 'immutable_datetime',
            'runner_started_at' => 'immutable_datetime',
            'lock_acquired_at' => 'immutable_datetime',
            'blocked_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'last_pull_request_event_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'reopened_by_reply_at' => 'immutable_datetime',
            'shared_work_started_at' => 'immutable_datetime',
            'first_comment_at' => 'immutable_datetime',
            'first_teleported_at' => 'immutable_datetime',
            'waiting_for_computer_at' => 'immutable_datetime',
            'owner_changed_at' => 'immutable_datetime',
            'taken_over_at' => 'immutable_datetime',
            'messages_paused_at' => 'immutable_datetime',
            'queued_for_slot_at' => 'immutable_datetime',
            'restore_requested_at' => 'immutable_datetime',
            'stack_stopped_at' => 'immutable_datetime',
            'split_requested_at' => 'immutable_datetime',
            'start_requested_at' => 'immutable_datetime',
            'standing_instructions_delivered_at' => 'immutable_datetime',
            'preview_last_request_at' => 'immutable_datetime',
            'has_preview_app' => 'boolean',
            'pull_request_opening_at' => 'immutable_datetime',
            'unpushed_commits_at' => 'immutable_datetime',
            'publish_acknowledged_at' => 'immutable_datetime',
            'asked_by_user_ids' => 'array',
            'brief_files' => 'array',
            'former_owner_ids' => 'array',
            'title_source' => ThreadTitleSource::class,
            'opens_pull_request' => 'boolean',
            'steps' => 'array',
            'open_questions' => 'array',
            'waiting_priority_at' => 'immutable_datetime',
            'place_taken_at' => 'immutable_datetime',
            'work_saved_at' => 'immutable_datetime',
            'left_sandbox_servers' => 'array',
            'walkthrough_requested_at' => 'immutable_datetime',
            'walkthrough_filming_skipped_at' => 'immutable_datetime',
            'all_ready_notified_at' => 'immutable_datetime',
            'holds_text_of_another_thread' => 'boolean',
            'outside_text_at' => 'immutable_datetime',
            'is_idea' => 'boolean',
            'idea_let_go_at' => 'immutable_datetime',
            'idea_rested_at' => 'immutable_datetime',
            'idea_rests_until' => 'immutable_date:Y-m-d',
            'idea_wakes_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $thread): void {
            $thread->settlePublicRepoLimits();

            // Other threads write the text of a project, and the session keeps it after the thread left.
            if ($thread->isDirty('project_id') && $thread->project_id !== null) {
                $thread->holds_text_of_another_thread = true;
            }
        });
        static::saved(function (self $thread): void {
            if ($thread->wasRecentlyCreated || $thread->wasChanged(['repo', 'root_thread_id', 'owner_user_id'])) {
                app(RepositoryPeople::class)->forgetFamilies();
            }
        });
    }

    /**
     * Whether the thread works under the limits of a public repo. The value is set when the thread is created and when
     * its repo changes before it did any work, as a thread from a channel can get its repo later. No other save
     * touches it. The stored visibility decides; GitHub is never asked here.
     */
    private function settlePublicRepoLimits(): void
    {
        if (! $this->exists) {
            $this->has_public_repo_limits = $this->limitsFromParentOrRepo();

            return;
        }

        if ($this->isDirty('repo') && ! $this->hasStartedWork()) {
            $this->has_public_repo_limits = $this->limitsFromParentOrRepo();

            return;
        }

        if ($this->isDirty('has_public_repo_limits') && array_key_exists('has_public_repo_limits', $this->original)) {
            $this->has_public_repo_limits = (bool) $this->getOriginal('has_public_repo_limits');
        }
    }

    /**
     * Any sub-thread of a limited thread is limited, whatever its repo. A sub-thread in its parent's repo, and a Research sub-thread whatever repo it reads, takes the parent's value:
     * it gets a copy of the parent's sandbox or works in it. Any other thread asks the stored visibility of its repo.
     */
    private function limitsFromParentOrRepo(): bool
    {
        $parent = $this->parent_thread_id === null ? null : self::query()->withoutGlobalScopes()->find($this->parent_thread_id);

        if ($parent?->has_public_repo_limits === true) {
            return true;
        }

        if ($parent !== null && ($this->isResearchChild() || $parent->repo === $this->repo)) {
            return (bool) $parent->has_public_repo_limits;
        }

        return $this->primaryRepositoryRow()?->isPublicOnGitHub() === true;
    }

    /**
     * True once a run exists or a sandbox was made. A sandbox is built with the access the repo had then, so from here
     * on the thread keeps the limits it started with.
     */
    public function hasStartedWork(): bool
    {
        return $this->sandbox_container !== null
            || $this->sandbox_state !== ThreadSandboxState::None
            || $this->runs()->exists();
    }

    /**
     * Set while a sub-thread that could not copy its parent gets a sandbox from the template, so it is placed like a new
     * thread. No column: the next start tries the copy again.
     */
    public bool $startsFromTemplate = false;

    /** The Incus server the sandbox lives on; the main server counts when none is stored. */
    public function sandboxServer(): string
    {
        return $this->sandbox_host === null || $this->sandbox_host === '' ? SandboxReference::LOCAL : $this->sandbox_host;
    }

    /**
     * True while a container of the thread is or can be on its server: its sandbox, one that a first start was making, or
     * one that could not be deleted. The host of a sandbox that is gone says nothing.
     */
    public function isBoundToServer(): bool
    {
        return ! $this->isWithoutSandbox()
            || $this->hasUndeletedCopy()
            || ($this->sandbox_state === ThreadSandboxState::None && $this->sandbox_container !== null);
    }

    /**
     * A thread without a sandbox names a container on another server only from just before the copy that makes it until
     * the sandbox runs or the container is deleted. No turn ran in it, so it holds no work, but it can hold private files.
     */
    public function hasUndeletedCopy(): bool
    {
        return $this->isWithoutSandbox()
            && $this->sandbox_container !== null
            && $this->sandboxServer() !== SandboxReference::LOCAL;
    }

    public function isWithoutSandbox(): bool
    {
        return in_array($this->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true);
    }

    private function primaryRepositoryRow(): ?Repository
    {
        return $this->hasRepository() ? Repository::query()->where('slug', $this->repo)->first() : null;
    }

    /** The thread whose sandbox a research sub-thread works in, read anew. Null for any other thread. */
    public function sandboxParent(): ?self
    {
        return $this->isResearchChild() ? self::query()->withoutGlobalScopes()->find($this->parent_thread_id) : null;
    }

    /**
     * The threads that work in the sandbox of this one: itself and its research sub-threads. Also after it lost that sandbox.
     *
     * @return Collection<int, self>
     */
    public function sandboxUsers(): Collection
    {
        return self::query()->withoutGlobalScopes()
            ->whereKey($this->id)
            ->orWhere(fn (Builder $query) => $query->where('parent_thread_id', $this->id)->where('kind', ThreadKind::Research))
            ->orderBy('id')
            ->get();
    }

    /**
     * True when the thread works under the limits of a public repo. A research sub-thread answers as its parent.
     */
    public function hasPublicRepoLimits(): bool
    {
        return $this->sandboxParent()?->hasPublicRepoLimits() ?? $this->has_public_repo_limits;
    }

    /**
     * True when the stored visibility of the primary repo says public and the thread started without the limits. An
     * unknown value is not enough: work that began while the repo was known private goes on. A research sub-thread
     * answers as its parent.
     */
    public function repositoryBecamePublic(): bool
    {
        $parent = $this->sandboxParent();

        if ($parent !== null) {
            return $parent->repositoryBecamePublic();
        }

        $repository = $this->primaryRepositoryRow();

        return ! $this->has_public_repo_limits && $repository !== null && ! $repository->is_workspace && $repository->github_visibility === GitHubVisibility::Public;
    }

    /**
     * True when the primary repo is public on GitHub (an unknown value counts as public) and the thread started
     * without the limits, so it may hold private access. It must not take a turn or push. A research sub-thread answers as its parent.
     */
    public function lostPrivateAccess(): bool
    {
        $parent = $this->sandboxParent();

        if ($parent !== null) {
            return $parent->lostPrivateAccess();
        }

        return ! $this->has_public_repo_limits && $this->primaryRepositoryRow()?->isPublicOnGitHub() === true;
    }

    public function sessionStoreToken(): string
    {
        return hash_hmac('sha256', 'session-store:' . $this->getKey(), (string) config('app.key'));
    }

    /**
     * Drops only the visibility scope, for internal code that must see hidden rows.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeWithoutVisibilityScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(VisibleThreadScope::class);
    }

    /** The blocks of a sandbox that keep a turn from its start, also the turn of a research sub-thread that works in it. */
    public const SANDBOX_BLOCKS = [ThreadBlockReason::RestoreFailed, ThreadBlockReason::ServerUnreachable];

    /**
     * Keeps the threads that nothing blocks. A research sub-thread waits too while the sandbox of its parent is blocked.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeUnblocked(Builder $query): Builder
    {
        return $query->whereNull('blocked_reason')->whereNot(fn (Builder $waiting) => $waiting
            ->where('kind', ThreadKind::Research)
            ->whereHas('parent', fn (Builder $parent) => $parent->withoutGlobalScopes()->whereIn('blocked_reason', self::SANDBOX_BLOCKS)));
    }

    /**
     * Keeps the threads the user may see; see ThreadAccess.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return app(ThreadAccess::class)->scopeVisibleTo($query, $user);
    }

    /**
     * Hides threads that are not meant for people to browse, such as repository research.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query->where('threads.source', '!=', ThreadSource::RepositoryResearch->value)
            ->where(fn (Builder $open) => $open->whereNull('threads.close_reason')->orWhere('threads.close_reason', '!=', ThreadCloseReason::AutomationQuiet->value));
    }

    /**
     * Keeps the ideas that are in this state now; the SQL side of {@see IdeaState::of()}.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeIdeaIn(Builder $query, IdeaState $state): Builder
    {
        return match ($state) {
            IdeaState::LetGo => $query->whereNotNull('threads.idea_let_go_at'),
            IdeaState::Growing => $query->whereNull('threads.idea_let_go_at')->whereNull('threads.idea_rested_at'),
            IdeaState::Awake => $query->whereNull('threads.idea_let_go_at')->whereNotNull('threads.idea_rested_at')->where('threads.idea_wakes_at', '<=', now()),
            IdeaState::Resting => $query->whereNull('threads.idea_let_go_at')->whereNotNull('threads.idea_rested_at')
                ->where(fn (Builder $wakes) => $wakes->whereNull('threads.idea_wakes_at')->orWhere('threads.idea_wakes_at', '>', now())),
        };
    }

    /**
     * Keeps threads from any of the given source keys; unknown keys are ignored and no keys means no filter.
     *
     * @param  Builder<covariant Thread>  $query
     * @param  list<string>  $keys
     * @return Builder<covariant Thread>
     */
    public function scopeWhereSources(Builder $query, array $keys): Builder
    {
        $sources = array_values(array_filter($keys, fn (string $key): bool => ThreadSource::tryFrom($key) !== null));

        return $sources === [] ? $query : $query->whereIn('threads.source', $sources);
    }

    /**
     * Keeps threads started by any of the given starters: `user:<id>`, `name:<author>` or `yak`.
     *
     * @param  Builder<covariant Thread>  $query
     * @param  list<string>  $keys
     * @return Builder<covariant Thread>
     */
    public function scopeWhereStarters(Builder $query, array $keys): Builder
    {
        if ($keys === []) {
            return $query;
        }

        return $query->where(function (Builder $starters) use ($keys): void {
            foreach ($keys as $key) {
                if ($key === 'yak') {
                    $starters->orWhere(fn (Builder $yak) => $yak->whereNull('threads.created_by_user_id')->whereNull('threads.starter_name'));
                } elseif (str_starts_with($key, 'user:') && ctype_digit(substr($key, 5))) {
                    $starters->orWhere('threads.created_by_user_id', (int) substr($key, 5));
                } elseif (str_starts_with($key, 'name:')) {
                    $starters->orWhere(fn (Builder $named) => $named->whereNull('threads.created_by_user_id')->where('threads.starter_name', substr($key, 5)));
                }
            }
        });
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function ownerDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'owner_device_id');
    }

    /**
     * @return HasMany<Teleport, $this>
     */
    public function teleports(): HasMany
    {
        return $this->hasMany(Teleport::class);
    }

    /**
     * @return HasMany<HeldThreadEvent, $this>
     */
    public function heldEvents(): HasMany
    {
        return $this->hasMany(HeldThreadEvent::class);
    }

    public function openTeleport(): ?Teleport
    {
        return $this->teleports()->whereIn('state', TeleportState::nonTerminal())->latest('id')->first();
    }

    /**
     * @return HasMany<YakTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(YakTask::class);
    }

    /**
     * @return HasMany<ThreadLinearIssue, $this>
     */
    public function linearIssues(): HasMany
    {
        return $this->hasMany(ThreadLinearIssue::class);
    }

    /**
     * The task the thread works on now: the latest by id. The open question, answers, needs-you and sends all use it.
     */
    public function headTask(): ?YakTask
    {
        return $this->isHeadTaskRemembered ? $this->rememberedHeadTask : $this->tasks()->latest('id')->first();
    }

    /**
     * True when something is about to give the thread its sandbox: its first task is being picked up, which writes a turn
     * only once the sandbox runs, or a turn waits. False while the thread is blocked and after that task ended.
     */
    public function isAboutToGetSandbox(): bool
    {
        return $this->blocked_reason === null
            && (in_array($this->headTask()?->status, [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying], true) || ThreadTurns::activeTurn($this) !== null);
    }

    /**
     * Reads the head task once for the rest of this instance's life. Only a short-lived request that builds a page uses it:
     * a task added later is not seen.
     */
    public function rememberHeadTask(): void
    {
        $this->isHeadTaskRemembered = false;
        $this->rememberedHeadTask = $this->headTask();
        $this->isHeadTaskRemembered = true;
    }

    private bool $isHeadTaskRemembered = false;

    private ?YakTask $rememberedHeadTask = null;

    /**
     * The owner of pending messages: the root of the thread's first task.
     */
    public function messagesRootTask(): YakTask
    {
        return $this->messagesRootTaskOrNull() ?? throw (new ModelNotFoundException)->setModel(YakTask::class);
    }

    /**
     * The same root, or null for a thread that has no task yet.
     */
    public function messagesRootTaskOrNull(): ?YakTask
    {
        return $this->tasks()->oldest('id')->first()?->rootTask();
    }

    /**
     * The person who paused the thread's queue.
     *
     * @return BelongsTo<User, $this>
     */
    public function queuePausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'queue_paused_by_user_id');
    }

    /**
     * The task that carries the thread's branch, pull request and artifacts: the latest one with a branch, else the latest.
     */
    public function pullRequestTask(): ?YakTask
    {
        return $this->tasks()->whereNotNull('branch_name')->latest('id')->first()
            ?? $this->tasks()->latest('id')->first();
    }

    /**
     * Each run is one turn.
     *
     * @return HasMany<TaskRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(TaskRun::class);
    }

    /**
     * The agents and workflows Claude started in this thread.
     *
     * @return HasMany<ThreadAgent, $this>
     */
    public function agents(): HasMany
    {
        return $this->hasMany(ThreadAgent::class);
    }

    /**
     * The latest captured diff of the sandbox's working tree.
     *
     * @return HasOne<ThreadDiff, $this>
     */
    public function diff(): HasOne
    {
        return $this->hasOne(ThreadDiff::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_thread_id');
    }

    /**
     * The plan this main thread proposed.
     *
     * @return HasOne<ThreadPlan, $this>
     */
    public function plan(): HasOne
    {
        return $this->hasOne(ThreadPlan::class);
    }

    /**
     * The plan part this sub-thread works on.
     *
     * @return HasOne<ThreadPlanPart, $this>
     */
    public function planPart(): HasOne
    {
        return $this->hasOne(ThreadPlanPart::class, 'child_thread_id');
    }

    /**
     * What a list calls a sub-thread: the name of its plan part, else a title that is short already, else its own name in words.
     * A list selects `plan_part_name` with the threads, so that the names cost no query of their own.
     */
    public function shortName(): string
    {
        $partName = array_key_exists('plan_part_name', $this->attributes) ? $this->attributes['plan_part_name'] : $this->planPart?->name;
        $isTitleShort = filled($this->title) && mb_strlen($this->title) <= 24;

        // A generated name can end in a few random characters that tell a person nothing.
        return $partName
            ?? ($isTitleShort ? $this->title : Str::ucfirst(str_replace('-', ' ', (string) preg_replace('/-(?=[a-z]*\d)(?=\d*[a-z])[a-z0-9]{4,6}$/', '', $this->name))));
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function root(): BelongsTo
    {
        // Unscoped: access decisions must see a root the viewer cannot.
        return $this->belongsTo(self::class, 'root_thread_id')->withoutGlobalScopes();
    }

    /**
     * This thread's id and the ids of its direct sub-threads only (no deeper levels): the threads whose API responses a note on this thread may point at.
     *
     * @return list<int>
     */
    public function idsWithSubThreads(): array
    {
        return array_values([$this->id, ...array_map(intval(...), self::query()->withoutGlobalScopes()->where('parent_thread_id', $this->id)->pluck('id')->all())]);
    }

    /**
     * @return HasMany<Thread, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_thread_id');
    }

    /**
     * People a private root thread is shared with.
     *
     * @return HasMany<ThreadShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(ThreadShare::class);
    }

    /**
     * The people who have acted in this thread, in the order they first did.
     *
     * @return HasMany<ThreadParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ThreadParticipant::class)->orderBy('position');
    }

    /**
     * @return HasMany<StepHold, $this>
     */
    public function holds(): HasMany
    {
        return $this->hasMany(StepHold::class);
    }

    /**
     * @return HasMany<ThreadComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ThreadComment::class);
    }

    /**
     * @return HasMany<ThreadDecision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(ThreadDecision::class);
    }

    /**
     * @return HasMany<ThreadNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(ThreadNote::class);
    }

    /**
     * True once a second person has acted: attribution marks show for work after that moment.
     */
    public function hasSharedWork(): bool
    {
        return $this->shared_work_started_at !== null;
    }

    /**
     * @return HasMany<ThreadRepository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(ThreadRepository::class)->orderBy('id');
    }

    /**
     * @return HasOne<ThreadRepository, $this>
     */
    public function primaryRepository(): HasOne
    {
        return $this->hasOne(ThreadRepository::class)->where('role', 'primary');
    }

    /**
     * @return HasMany<ThreadSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(ThreadSession::class);
    }

    /**
     * @return HasMany<ThreadRestoreStep, $this>
     */
    public function restoreSteps(): HasMany
    {
        return $this->hasMany(ThreadRestoreStep::class)->orderBy('position');
    }

    /**
     * True while the last restore of the sandbox has steps to do. A turn that Claude worked on since then shows that
     * the sandbox is in use as it is.
     */
    public function hasUnfinishedRestore(): bool
    {
        $restoreBeganAt = $this->restoreSteps()->whereNotIn('status', [RestoreStepStatus::Succeeded, RestoreStepStatus::Skipped])->value('created_at');

        return $restoreBeganAt !== null && ! $this->runs()->where('agent_started_at', '>=', $restoreBeganAt)->exists();
    }

    /**
     * True while a running sandbox still gets its checkout and setup. The first start of a sub-thread copies the sandbox of
     * its parent and records no steps; its start request stands until that start ended. A step that began too long ago
     * belongs to a job that died.
     */
    public function isSandboxBeingBuilt(): bool
    {
        if ($this->sandbox_state !== ThreadSandboxState::Running) {
            return false;
        }

        return $this->start_requested_at !== null
            || ($this->restoreSteps()->where('status', RestoreStepStatus::Failed)->doesntExist()
                && $this->hasUnfinishedRestore()
                && $this->restoreSteps()->where('started_at', '>=', now()->subSeconds(ThreadPreviewRestore::RUNNING_STEP_SECONDS))->exists());
    }

    /**
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function connectionsTurnedOnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connections_turned_on_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function takenOverBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_over_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * The person who asked for the rest of this idea.
     *
     * @return BelongsTo<User, $this>
     */
    public function ideaRestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'idea_rested_by_user_id');
    }

    /**
     * The thread's current session: the most recent `main` row.
     */
    public function activeSession(): ?ThreadSession
    {
        return $this->sessions()->where('kind', ThreadSessionKind::Main)->orderByDesc('id')->first();
    }

    /**
     * True while a turn is running in this thread's sandbox or in any thread
     * sharing its container, or while a human holds the sandbox. A turn that
     * waits for a person to retry a failed restore keeps nothing busy.
     *
     * @param  bool  $ignoresWaitingTurn  A turn that waits in the line for a place keeps nothing busy either.
     */
    public function isSandboxBusy(bool $ignoresWaitingTurn = false): bool
    {
        $sharing = self::query()->withoutGlobalScopes()
            ->when(
                $this->sandbox_container !== null,
                fn (Builder $query) => $query->where('sandbox_container', $this->sandbox_container),
                fn (Builder $query) => $query->whereKey($this->id),
            );

        $blockedReason = ($this->sandboxParent() ?? $this)->blocked_reason;
        $isTurnIdle = $blockedReason === ThreadBlockReason::RestoreFailed || ($ignoresWaitingTurn && $blockedReason === ThreadBlockReason::WaitingForSandbox);
        $locked = (clone $sharing)
            ->where('lock_holder', '!=', ThreadLockHolder::None->value)
            ->when($isTurnIdle, fn (Builder $query) => $query->whereDoesntHave('runs', fn (Builder $run) => $run->whereIn('turn_state', ThreadTurns::WAITING_STATES)));

        if (($this->lock_holder !== ThreadLockHolder::None && ! $isTurnIdle) || $locked->exists()) {
            return true;
        }

        // Agents run on after Claude's reply, so the sandbox stays awake for them.
        return TaskRun::query()
            ->where('turn_state', TurnState::Running)
            ->whereIn('thread_id', $sharing->select('id'))
            ->exists()
            || (ThreadAgent::isEnabled() && ThreadAgent::query()->running()->whereIn('thread_id', $sharing->select('id'))->exists());
    }

    /**
     * False for a thread whose repository is not chosen yet: it has no
     * repository row and never gets a sandbox.
     */
    public function hasRepository(): bool
    {
        return $this->repo !== self::UNKNOWN_REPOSITORY;
    }

    /**
     * True while the thread works in the workspace, which holds files but no repository.
     */
    public function isWorkspaceOnly(): bool
    {
        return $this->repo === Repository::WORKSPACE_SLUG;
    }

    public function isChild(): bool
    {
        return $this->parent_thread_id !== null;
    }

    public function isResearchChild(): bool
    {
        return $this->isChild() && $this->kind === ThreadKind::Research;
    }

    /**
     * A research child runs as a second runner in its parent's container.
     */
    public function sharesParentSandbox(): bool
    {
        if (! $this->isResearchChild() || $this->sandbox_container === null) {
            return false;
        }

        return $this->sandbox_container === self::query()->withoutGlobalScopes()->whereKey($this->parent_thread_id)->value('sandbox_container');
    }

    /**
     * @return HasMany<ThreadApiRequest, $this>
     */
    public function apiRequests(): HasMany
    {
        return $this->hasMany(ThreadApiRequest::class)->where('is_kept', true);
    }

    /**
     * @return HasMany<ThreadApiResponse, $this>
     */
    public function apiResponses(): HasMany
    {
        return $this->hasMany(ThreadApiResponse::class)->whereHas('request', fn ($query) => $query->where('is_kept', true));
    }

    /**
     * @return HasMany<ThreadConnectionRequest, $this>
     */
    public function connectionRequests(): HasMany
    {
        return $this->hasMany(ThreadConnectionRequest::class);
    }

    public function isRoot(): bool
    {
        return $this->parent_thread_id === null;
    }

    /**
     * The run of an automation that started this thread with `start_thread`.
     *
     * @return BelongsTo<AutomationRun, $this>
     */
    public function startedByRun(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'started_by_run_id');
    }

    /**
     * Whether the family works for an automation: its limits hold in every turn that no person asked for.
     */
    public function isOfAutomation(): bool
    {
        $root = $this->rootThread();

        return $root->automation_run_id !== null || $root->source === ThreadSource::Automation;
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The project of the whole family, which hangs on the main thread.
     */
    public function currentProject(): ?Project
    {
        $projectId = $this->rootThread()->project_id;

        return $projectId === null ? null : Project::query()->find($projectId);
    }

    /**
     * The top of this thread's stack; the thread itself when it has no parent.
     */
    public function rootThread(): self
    {
        if ($this->root_thread_id === null) {
            return $this;
        }

        return $this->root ?? $this;
    }

    /**
     * A sub-thread is as visible as its root.
     */
    public function effectiveVisibility(): ThreadVisibility
    {
        return $this->rootThread()->visibility;
    }

    /**
     * A sub-thread belongs to its root's owner.
     */
    public function effectiveOwnerUserId(): ?int
    {
        return $this->rootThread()->owner_user_id;
    }

    /**
     * Whom Yak asks and tells in the place of this person: the owner, once the person handed the thread on. The person
     * stays its starter, and the requests they made stay theirs.
     */
    public function standInFor(?int $userId): ?int
    {
        return $this->isHandedOnBy($userId) ? $this->rootThread()->owner_user_id : $userId;
    }

    /**
     * Whether this person gave the thread to somebody who owns it now. Not true any more once the person owns it again,
     * or once the account of the new owner is gone.
     */
    public function isHandedOnBy(?int $userId): bool
    {
        $root = $this->rootThread();

        return $userId !== null && ! in_array($root->owner_user_id, [null, $userId], true) && in_array($userId, $root->former_owner_ids ?? [], true);
    }

    public function isPrivate(): bool
    {
        return $this->effectiveVisibility() === ThreadVisibility::Private;
    }

    public function isOpen(): bool
    {
        return $this->status === ThreadStatus::Open;
    }

    /**
     * @return list<string>
     */
    protected function threadStateColumns(): array
    {
        return ['status', 'owner_side', 'owner_device_id', 'blocked_reason', 'sandbox_state', 'last_activity_at', 'last_pull_request_event_at', 'closed_at', 'close_reason', 'current_step', 'title', 'owner_user_id', 'queued_for_slot_at', 'start_requested_at', 'stack_stopped_at', 'queue_paused_reason', 'unpushed_commits_error', 'publish_acknowledged_at', 'idea_let_go_at', 'idea_rested_at', 'idea_wakes_at', 'project_id'];
    }

    protected function threadIdForStates(): ?int
    {
        return $this->id;
    }
}
