<?php

namespace App\Models;

use App\Enums\ConflictFixState;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Models\Concerns\HasCommitChecks;
use App\Models\Concerns\RecordsThreadStates;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Stacks\StackProgress;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadShowChanged;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A repository checked out in a thread's sandbox.
 *
 * @property int $thread_id
 * @property string $repo
 * @property RepositoryRole $role
 * @property string $sandbox_path
 * @property RepositorySetupStatus $setup_status
 * @property string|null $setup_error
 * @property int|null $merge_position
 * @property string|null $branch
 * @property string|null $pull_request_url
 * @property bool $pull_request_opened_by_yak
 * @property string|null $pull_request_author_login
 * @property int|null $pull_request_number
 * @property string|null $pull_request_state
 * @property string|null $pull_request_title
 * @property Carbon|null $pull_request_closed_at
 * @property Carbon|null $previous_pull_request_ended_at when the pull request before the current one was merged or closed
 * @property bool $pull_request_is_draft
 * @property bool|null $merge_keeps_open what the person who merged it in Yak chose for the thread; null leaves it to `threads.remaining_work`
 * @property int|null $merged_by_user_id who merged it, or whose waiting merge chose what happens to the thread
 * @property bool $merge_waits_for_message the person who merged it chose to close the thread, and work that the agent named later keeps it open: that work never starts by itself
 * @property array<string, array{state: string, commitSha: string|null}>|null $pull_request_reviews
 * @property list<string>|null $pull_request_requested_reviewers lower-cased logins of the people asked to review
 * @property string|null $pull_request_review_decision what GitHub says of approvals: review_required, approved, changes_requested, or none when it asks for none; null until it was read
 * @property int|null $pull_request_required_approvals how many approvals the base branch asks for, when GitHub tells
 * @property CarbonImmutable|null $pull_request_review_requested_at when a person was last asked to review
 * @property array<string, string>|null $pull_request_reviewed_marks lower-cased login => head sha marked reviewed in Yak
 * @property bool|null $base_has_required_checks
 * @property string|null $pull_request_mergeable_state
 * @property string|null $pull_request_base_branch
 * @property ConflictFixState|null $conflict_fix_state
 * @property int|null $conflict_fix_run_id the turn of the latest conflict fix
 * @property string|null $conflict_fix_head_sha the commit Yak last tried to fix the conflicts of
 * @property Carbon|null $pull_request_opened_at
 * @property string|null $pull_request_head_sha
 * @property CarbonImmutable|null $pull_request_head_moved_at when the head last moved to another commit
 * @property int|null $review_rounds the fix turns the review loop started since a person last acted
 * @property string|null $review_stopped_for why the loop waits for a person: rounds, returned, failed, no_push or person
 * @property string|null $review_notified_for the stop the person was told about
 * @property CarbonImmutable|null $review_acted_at when a person last acted on the loop
 * @property CarbonImmutable|null $feedback_synced_at when GitHub last said what people wrote on the pull request
 * @property CarbonImmutable|null $feedback_sync_failed_at when it last did not answer, until it does again
 * @property int|null $review_fix_run_id the fix turn that runs, or ended and is not finished by the server yet
 * @property string|null $review_fix_base_sha the head the latest fix turn started from
 * @property bool|null $review_fix_is_clean whether the sandbox held that head and nothing else when the turn started
 * @property int $ci_retry_count
 * @property string|null $last_refresh_commit
 * @property string|null $setup_output
 * @property string|null $add_reason
 * @property string|null $added_by `start`, `claude` or `teleport`
 * @property bool $is_context_by_person a person gave it the role context, at the start or later in the thread
 * @property CarbonImmutable|null $setup_started_at
 * @property string|null $ci_status
 * @property array<int, array{name: string, state: string, durationSeconds?: int|null, excerpt?: string|null, url?: string|null, testClasses?: list<string>}>|null $ci_checks
 * @property CarbonImmutable|null $waiting_on_default_branch_at set while a red branch waits for the default branch to pass the checks that fail on both
 * @property list<string>|null $default_branch_wait_checks
 * @property list<int>|null $awaited_fix_task_ids the tasks whose fixes the wait is for; it counts only while `waiting_on_default_branch_at` is set
 * @property list<int>|null $declined_fix_task_ids the tasks whose fixes this branch does not wait for, because a person asked for the fix here
 * @property string|null $last_commit_sha
 * @property string|null $last_pushed_sha
 * @property string|null $merge_reason
 * @property int|null $additions the lines GitHub counts on the open pull request
 * @property int|null $deletions
 * @property int|null $changed_files
 * @property CarbonImmutable|null $ci_started_at
 * @property CarbonImmutable|null $ci_finished_at
 */
class ThreadRepository extends Model
{
    use RecordsThreadStates;

    /** Under the sandbox user's home, the one place the runner user can create directories. */
    public const EXTRAS_ROOT = '/home/yak/extras';

    use HasCommitChecks;

    /** @use HasFactory<ThreadRepositoryFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'role' => 'primary',
        'setup_status' => 'pending',
        'ci_retry_count' => 0,
    ];

    /**
     * A push, and a pull request that opens, ends or changes its CI result, can move the whole stack on. Open pages hear
     * about the pull request, also when it leaves the row.
     */
    protected static function booted(): void
    {
        static::saving(function (self $row): void {
            if ($row->isDirty('pull_request_head_sha') && ! $row->isDirty('pull_request_head_moved_at')) {
                $row->pull_request_head_moved_at = now();
            }
        });

        // GitHub has not judged the new commit yet, so the conflicts of the one before it say nothing about it.
        static::saving(function (self $row): void {
            if ($row->exists && $row->isDirty('last_pushed_sha') && ! $row->isDirty('pull_request_mergeable_state') && $row->pull_request_mergeable_state === 'dirty') {
                $row->pull_request_mergeable_state = 'unknown';
            }
        });

        static::deleted(fn () => app(RepositoryPeople::class)->forgetFamilies());
        static::saved(function (self $row): void {
            if ($row->wasRecentlyCreated || $row->wasChanged(['repo', 'thread_id'])) {
                app(RepositoryPeople::class)->forgetFamilies();
            }

            if ($row->wasChanged(['pull_request_state', 'pull_request_number', 'pull_request_url', 'ci_status', 'last_pushed_sha'])) {
                DB::afterCommit(fn () => rescue(fn () => app(StackProgress::class)->check($row->thread_id)));
            }

            if ($row->pull_request_url !== null && $row->wasChanged(['pull_request_head_sha', 'pull_request_requested_reviewers', 'pull_request_reviews', 'pull_request_review_decision', 'pull_request_mergeable_state'])) {
                ThreadPageRevision::bumpForPullRequest($row->pull_request_url);
            }

            $hasNewConflictState = $row->wasChanged('conflict_fix_state') || ($row->wasChanged('pull_request_mergeable_state') && in_array('dirty', [$row->pull_request_mergeable_state, $row->getPrevious()['pull_request_mergeable_state'] ?? null], true));

            if ($row->wasChanged('pull_request_number') || ($row->pull_request_number !== null && ($hasNewConflictState || $row->wasRecentlyCreated || $row->wasChanged(['pull_request_state', 'pull_request_is_draft', 'ci_status'])))) {
                ThreadShowChanged::publish($row->thread_id);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => RepositoryRole::class,
            'conflict_fix_state' => ConflictFixState::class,
            'setup_status' => RepositorySetupStatus::class,
            'setup_started_at' => 'datetime',
            'ci_checks' => 'array',
            'waiting_on_default_branch_at' => 'immutable_datetime',
            'default_branch_wait_checks' => 'array',
            'awaited_fix_task_ids' => 'array',
            'declined_fix_task_ids' => 'array',
            'pull_request_closed_at' => 'datetime',
            'previous_pull_request_ended_at' => 'datetime',
            'pull_request_head_moved_at' => 'immutable_datetime',
            'review_acted_at' => 'immutable_datetime',
            'feedback_synced_at' => 'immutable_datetime',
            'feedback_sync_failed_at' => 'immutable_datetime',
            'review_fix_is_clean' => 'boolean',
            'is_context_by_person' => 'boolean',
            'pull_request_is_draft' => 'boolean',
            'merge_keeps_open' => 'boolean',
            'merge_waits_for_message' => 'boolean',
            'pull_request_opened_by_yak' => 'boolean',
            'pull_request_reviews' => 'array',
            'pull_request_requested_reviewers' => 'array',
            'pull_request_review_requested_at' => 'immutable_datetime',
            'pull_request_reviewed_marks' => 'array',
            'base_has_required_checks' => 'boolean',
            'pull_request_opened_at' => 'datetime',
            'ci_started_at' => 'datetime',
            'ci_finished_at' => 'datetime',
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
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class, 'repo', 'slug');
    }

    public function isPrimary(): bool
    {
        return $this->role === RepositoryRole::Primary;
    }

    /** The primary comes with the sandbox's template and has no setup of its own, so its stored status never moves. */
    public function shownSetupStatus(): RepositorySetupStatus
    {
        return $this->isPrimary() ? RepositorySetupStatus::Ready : $this->setup_status;
    }

    public function isExtra(): bool
    {
        return ! $this->isPrimary();
    }

    /** The part of the repository's GitHub name after the owner. */
    public function shortName(): string
    {
        return Str::afterLast(Repository::githubNameFor($this->repo), '/');
    }

    public function getsPullRequest(): bool
    {
        return in_array($this->role, [RepositoryRole::Primary, RepositoryRole::Changes], true);
    }

    /**
     * @param  list<string>  $takenPaths
     */
    public static function sandboxPathFor(string $slug, RepositoryRole $role, array $takenPaths = []): string
    {
        if ($role === RepositoryRole::Primary) {
            return '/workspace';
        }

        $path = self::EXTRAS_ROOT . '/' . Str::afterLast($slug, '/');

        return in_array($path, $takenPaths, true) ? self::EXTRAS_ROOT . '/' . str_replace('/', '-', $slug) : $path;
    }

    public function hasOpenPullRequest(): bool
    {
        if ($this->pull_request_state !== null) {
            return $this->pull_request_state === 'open';
        }

        if ($this->pull_request_url === null) {
            return false;
        }

        $task = YakTask::query()->where('pr_url', $this->pull_request_url)->first();

        return $task === null || $task->prState() === 'open';
    }

    public function hasEnded(): bool
    {
        return in_array($this->pull_request_state, ['merged', 'closed'], true);
    }

    /** Whether the ended pull request already had this commit. True when nobody knows its last commit, so the same work never gets a second one. */
    public function endedWith(string $commitSha): bool
    {
        return $this->hasEnded() && in_array($this->pull_request_head_sha ?? $this->last_pushed_sha, [null, $commitSha], true);
    }

    /** Whether GitHub has commits of the thread that no pull request holds yet. */
    public function hasPushWithoutPullRequest(): bool
    {
        return $this->isChangesRepo() && $this->last_pushed_sha !== null && $this->pull_request_state === null && $this->pull_request_url === null;
    }

    /**
     * Takes the ended pull request off the row and off the task, because a later commit never reaches it. Everything that
     * opens a pull request, or keeps the thread open for one, then sees work without one. The task keeps the time it
     * opened one, which says that its next commits need one too.
     */
    private function leavePullRequest(): void
    {
        YakTask::query()->where('thread_id', $this->thread_id)->where('pr_url', $this->pull_request_url)
            ->update(['previous_pr_merged_at' => DB::raw('coalesce(pr_merged_at, previous_pr_merged_at)'), 'pr_url' => null, 'pr_number' => null, 'pr_merged_at' => null, 'pr_closed_at' => null]);

        $this->forceFill([
            'pull_request_url' => null,
            'pull_request_opened_by_yak' => false,
            'pull_request_author_login' => null,
            'pull_request_number' => null,
            'pull_request_state' => null,
            'pull_request_title' => null,
            'previous_pull_request_ended_at' => $this->pull_request_closed_at ?? now(),
            'pull_request_closed_at' => null,
            'merge_keeps_open' => null,
            'merged_by_user_id' => null,
            'merge_waits_for_message' => false,
            'pull_request_opened_at' => null,
            'pull_request_reviews' => null,
            'pull_request_mergeable_state' => null,
            'pull_request_base_branch' => null,
            'conflict_fix_state' => null,
            'conflict_fix_head_sha' => null,
            'pull_request_head_sha' => null,
            'additions' => null,
            'deletions' => null,
            'changed_files' => null,
            'ci_retry_count' => 0,
            'review_rounds' => null,
            'review_stopped_for' => null,
            'review_notified_for' => null,
            'review_bypass' => null,
            'review_acted_at' => null,
            'feedback_synced_at' => null,
            'feedback_sync_failed_at' => null,
        ]);
    }

    /** The workspace is scratch space for files: it has no branch, no pull request and no change totals. */
    public function isWorkspace(): bool
    {
        return $this->repo === Repository::WORKSPACE_SLUG;
    }

    public function isChangesRepo(): bool
    {
        return $this->role !== RepositoryRole::Context && ! $this->isWorkspace();
    }

    /**
     * @param  Builder<ThreadRepository>  $query
     */
    #[Scope]
    protected function openPullRequests(Builder $query): void
    {
        $query->where('pull_request_state', 'open');
    }

    protected function changesThreadStates(): bool
    {
        return $this->wasRecentlyCreated || array_filter(array_keys($this->getChanges()), fn (string $column): bool => str_starts_with($column, 'pull_request_') || in_array($column, ['ci_status', 'merge_position', 'base_has_required_checks', 'conflict_fix_state'], true)) !== [];
    }
}
