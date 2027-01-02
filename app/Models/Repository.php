<?php

namespace App\Models;

use App\DataTransferObjects\RepositorySettings;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\DeleteSentryWorkflowsJob;
use App\Jobs\RemoveDatasetDataJob;
use App\Models\Scopes\VisibleRepositoryScope;
use App\Services\Repositories\RepositoryPeople;
use App\Services\RepositoryConfig;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\Repos\RepositoryConnection;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use Carbon\CarbonImmutable;
use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cast-backed attributes are declared here because Larastan resolves casts
 * from the `$casts` property only -- it does not read the `casts()` method
 * form this model uses, so without these it infers the raw column types.
 *
 * @property array<string, string>|null $build_credentials
 * @property string|null $setup_script_hash
 * @property string|null $preview_manifest_hash
 * @property string|null $test_command
 * @property array<int, string>|null $pr_review_path_excludes
 * @property array<int, string>|null $sentry_projects
 * @property array<string, mixed>|null $sentry_policy
 * @property int $pr_reviews_30d_count
 * @property int $tasks_count
 * @property int $automation_pr_budget Open pull requests that automations may have here at once; 0 means none.
 * @property int $tasks_recent_count
 * @property int|null $github_repo_id
 * @property string $github_full_name
 * @property int|null $github_installation_id the installation of the GitHub App on a personal account; null for the one in the config
 * @property array<string, mixed>|null $preview_manifest
 * @property array<string, mixed>|null $preview_env_overrides
 * @property int $current_template_version
 * @property int|null $sandbox_base_version
 * @property string|null $sandbox_base_extras_hash
 * @property bool|null $sandbox_built_limited
 * @property GitHubVisibility|null $github_visibility
 * @property bool $is_default
 * @property bool $is_workspace
 * @property bool $is_active
 * @property bool $pr_review_enabled
 * @property bool $pr_review_deep_enabled
 * @property string $pr_review_comment_style
 * @property list<array{name: string, description: string, argumentHint: ?string, kind: 'skill'|'command'}>|null $slash_commands
 * @property CarbonImmutable|null $slash_commands_captured_at
 * @property array<string, mixed>|null $pr_review_policy
 * @property array<string, mixed>|null $pr_review_deep_overrides
 * @property bool $deployments_enabled
 * @property bool $mac_builds_enabled
 * @property string|null $public_site_url
 * @property CarbonImmutable|null $config_read_at
 * @property CarbonImmutable|null $approval_checked_at
 * @property CarbonImmutable|null $people_read_at when Yak last read from GitHub who can open the repository
 * @property CarbonImmutable|null $pull_requests_synced_at when Yak last read all open pull requests of the repository
 * @property CarbonImmutable|null $co_owner_gate_enforced_at
 * @property int $approval_level
 * @property string $approval_mode
 * @property int|null $approval_changed_by_user_id
 * @property CarbonImmutable|null $approval_changed_at
 * @property string|null $config_commit_sha
 * @property string|null $config_read_error
 */
#[ScopedBy(VisibleRepositoryScope::class)]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory;

    /** The slug of the one repository that stands for "no repository": files without git. */
    public const WORKSPACE_SLUG = 'workspace';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['build_credentials'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_default' => false,
        'is_active' => true,
        'setup_status' => 'pending',
        'default_branch' => 'main',
        'pr_review_enabled' => false,
    ];

    /**
     * The repository that stands for work without a repository, created on first use.
     */
    public static function workspace(): self
    {
        return self::query()->firstOrCreate(['slug' => self::WORKSPACE_SLUG], [
            'name' => 'Workspace',
            'is_workspace' => true,
            'setup_status' => 'ready',
            'path' => '/home/yak/workspace',
            'ci_system' => 'none',
        ]);
    }

    /**
     * Repositories a person or a job may pick from: everything except the workspace.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSelectable(Builder $query): Builder
    {
        return $query->where($query->getModel()->getTable() . '.is_workspace', false);
    }

    /**
     * Drops only the visibility scope, for internal code in a request that must know every repository.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithoutVisibilityScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(VisibleRepositoryScope::class);
    }

    /**
     * The GitHub accounts that can open the repository; see {@see RepositoryPeople}.
     *
     * @return HasMany<RepositoryPerson, $this>
     */
    public function people(): HasMany
    {
        return $this->hasMany(RepositoryPerson::class);
    }

    /**
     * Repositories that link the given Sentry project slug.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForSentryProject(Builder $query, string $slug): Builder
    {
        return $query->whereJsonContains('sentry_projects', $slug);
    }

    /**
     * @return HasMany<SentryAlert, $this>
     */
    public function sentryAlerts(): HasMany
    {
        return $this->hasMany(SentryAlert::class);
    }

    protected static function booted(): void
    {
        static::saved(fn () => app(RepositoryPeople::class)->forget());
        static::deleted(fn () => app(RepositoryPeople::class)->forget());

        static::saving(function (self $repository): void {
            if ($repository->exists && ($repository->isDirty('git_url') || $repository->isDirty('github_full_name')) && ! $repository->isDirty('github_visibility')) {
                $repository->github_visibility = null;
            }
        });

        static::deleting(function (self $repository): void {
            // Before the delete: the foreign key then forgets which copies were its own.
            app(TemplateCopies::class)->revoke($repository);

            $repository->load('dataset.versions');

            // The alert rows cascade away with the repository, so the job carries the workflow ids.
            $workflowIds = $repository->sentryAlerts()->whereNotNull('workflow_id')->get()->map(fn (SentryAlert $alert): string => (string) $alert->workflow_id)->values()->all();

            if ($workflowIds !== []) {
                DeleteSentryWorkflowsJob::dispatch(array_values($workflowIds))->afterCommit();
            }
        });

        static::deleted(function (self $repository): void {
            ClaudeAccountRoute::query()->where('repo', $repository->slug)->delete();
            // A copy of GitHub's facts, and another repository may take the slug.
            PullRequest::query()->withoutGlobalScopes()->where('repo', $repository->slug)->delete();

            $dataset = $repository->dataset;

            if ($dataset !== null) {
                RemoveDatasetDataJob::dispatch($dataset->volume_name, array_values($dataset->versions->map(fn (DatasetVersion $version): string => $version->version)->all()))->afterCommit();
            }
        });

        static::updated(function (self $repository): void {
            if ($repository->wasChanged('setup_status')) {
                app(ThreadsAwaitingRepository::class)->repositoryStatusChanged($repository);
                app(TaskActions::class)->continueTasksAwaitingSetup($repository);
            }

            if ($repository->is_active && $repository->setup_status === 'ready' && ($repository->wasChanged('setup_status') || $repository->wasChanged('is_active'))) {
                rescue(fn () => app(RepositoryConnection::class)->continueWaiting($repository));
            }
        });
    }

    /**
     * A setup task that is failed from outside its own job (the reaper, a deploy drain)
     * never reaches the job's failure handler, so its repository would show a setup that
     * never finishes and the tasks parked on it would wait forever.
     */
    public static function markSetupFailedFor(YakTask $task): void
    {
        if ($task->mode !== TaskMode::Setup) {
            return;
        }

        self::where('setup_task_id', $task->id)
            ->whereIn('setup_status', ['pending', 'running'])
            ->get()
            ->each(fn (self $repository) => $repository->update(['setup_status' => 'failed']));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'build_credentials' => 'encrypted:array',
            'github_installation_id' => 'integer',
            'approval_checked_at' => 'immutable_datetime',
            'people_read_at' => 'immutable_datetime',
            'pull_requests_synced_at' => 'immutable_datetime',
            'github_visibility' => GitHubVisibility::class,
            'is_default' => 'boolean',
            'automation_pr_budget' => 'integer',
            'is_workspace' => 'boolean',
            'is_active' => 'boolean',
            'sandbox_base_version' => 'integer',
            'sandbox_built_limited' => 'boolean',
            'pr_review_enabled' => 'boolean',
            'pr_review_deep_enabled' => 'boolean',
            'sentry_projects' => 'array',
            'sentry_policy' => 'array',
            'slash_commands' => 'array',
            'slash_commands_captured_at' => 'immutable_datetime',
            'pr_review_path_excludes' => 'array',
            'pr_review_policy' => 'array',
            'pr_review_deep_overrides' => 'array',
            'deployments_enabled' => 'boolean',
            'mac_builds_enabled' => 'boolean',
            'preview_repair_enabled' => 'boolean',
            'preview_notes_policy_rewrite_enabled' => 'boolean',
            'preview_manifest' => 'array',
            'preview_env_overrides' => 'array',
            'current_template_version' => 'integer',
            'config_read_at' => 'immutable_datetime',
            'co_owner_gate_enforced_at' => 'immutable_datetime',
            'approval_level' => 'integer',
            'approval_changed_at' => 'immutable_datetime',
        ];
    }

    /** @return HasOne<Dataset, $this> */
    public function dataset(): HasOne
    {
        return $this->hasOne(Dataset::class);
    }

    /** True when a sandbox of the repository gets a data copy, which exists on the main server only. */
    public function hasDatasetVersion(): bool
    {
        return $this->dataset()->whereNotNull('current_version_id')->exists();
    }

    /** @return HasMany<RepositoryConfigFile, $this> */
    public function configFiles(): HasMany
    {
        return $this->hasMany(RepositoryConfigFile::class);
    }

    /**
     * The effective settings: the `.yak/` file on the default branch when it
     * has a value, otherwise the database column.
     */
    public function settings(): RepositorySettings
    {
        return new RepositorySettings($this, app(RepositoryConfig::class)->snapshot($this));
    }

    /**
     * The effective settings from the last stored read of `.yak/`. Web requests use this one, because
     * {@see settings()} may ask GitHub.
     */
    public function storedSettings(): RepositorySettings
    {
        return new RepositorySettings($this, app(RepositoryConfig::class)->fromStorage($this));
    }

    /** @return array<string, mixed> */
    public function reviewPolicy(): array
    {
        return array_replace([
            'mode' => 'off', 'allowed_paths' => [], 'blocked_paths' => [],
            'required_checks' => [], 'required_statuses' => [],
            'max_files' => 5, 'max_lines' => 150, 'max_risk_score' => 30,
            'min_confidence' => 80,
        ], $this->pr_review_policy ?? []);
    }

    /** The DEFCON level, 1 to 5; anything else reads as 1. */
    public function approvalLevel(): int
    {
        $level = (int) $this->approval_level;

        return $level >= 1 && $level <= 5 ? $level : 1;
    }

    /**
     * `off` at level 1, otherwise `shadow` or `enforce`.
     *
     * @return 'off'|'shadow'|'enforce'
     */
    public function approvalMode(): string
    {
        if ($this->approvalLevel() === 1) {
            return 'off';
        }

        return $this->approval_mode === 'enforce' ? 'enforce' : 'shadow';
    }

    public function setApproval(int $level, string $mode, ?User $changedBy): void
    {
        if ($level < 1 || $level > 5) {
            throw new InvalidArgumentException('The approval level must be 1 to 5.');
        }

        if (! in_array($mode, ['shadow', 'enforce'], true)) {
            throw new InvalidArgumentException('The approval mode must be shadow or enforce.');
        }

        $this->forceFill([
            'approval_level' => $level,
            'approval_mode' => $mode,
            'approval_changed_by_user_id' => $changedBy?->id,
            'approval_changed_at' => now(),
        ])->save();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Resolve a route key by its current slug, falling back to a former slug.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        if ($field !== null && $field !== 'slug') {
            return parent::resolveRouteBinding($value, $field);
        }

        $repository = self::findBySlugOrAlias((string) $value);

        return $repository?->is_workspace === true ? null : $repository;
    }

    /** Find a repository by its current slug, or by a slug it used to have. */
    public static function findBySlugOrAlias(string $slug): ?self
    {
        return self::where('slug', $slug)->first()
            ?? RepositorySlugAlias::with('repository')->where('slug', $slug)->first()?->repository;
    }

    /** @return HasMany<RepositorySlugAlias, $this> */
    public function slugAliases(): HasMany
    {
        return $this->hasMany(RepositorySlugAlias::class);
    }

    /**
     * The repository's current `owner/name` on GitHub.
     *
     * Normally equal to `slug` for repositories added from GitHub; it can differ
     * for plain slugs. Falls back to the slug for rows added before
     * the two were split apart.
     *
     * @return Attribute<string, string>
     */
    protected function githubFullName(): Attribute
    {
        return Attribute::get(fn (?string $value): string => $value ?: (string) $this->slug);
    }

    /**
     * Whether a pull request payload comes from a head repository other than
     * this one, by repository id when the payload carries both and by name otherwise.
     * A pull request without a head repository (a deleted fork) counts as a fork.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function opensFromFork(array $pullRequest): bool
    {
        $headRepository = (string) data_get($pullRequest, 'head.repo.full_name', '');

        if ($headRepository === '') {
            return true;
        }

        $headId = (int) data_get($pullRequest, 'head.repo.id', 0);
        $baseId = (int) data_get($pullRequest, 'base.repo.id', 0);

        if ($headId > 0 && $baseId > 0) {
            return $headId !== $baseId;
        }

        return strcasecmp($headRepository, (string) $this->github_full_name) !== 0;
    }

    /**
     * Map an internal repo slug to that repository's current GitHub name.
     *
     * For the call sites that only carry a slug string (`tasks.repo`,
     * `pr_reviews.repo`) rather than a Repository instance. Unknown slugs
     * pass straight through, matching the pre-rename behaviour.
     */
    public static function githubNameFor(string $slug): string
    {
        $fullName = self::where('slug', $slug)->value('github_full_name');

        return is_string($fullName) && $fullName !== '' ? $fullName : $slug;
    }

    /**
     * Find the repository a GitHub webhook payload refers to.
     *
     * Resolution order matters: GitHub's numeric repo id is immutable, the
     * full name changes on rename or transfer, and the slug is only a
     * fallback for rows whose GitHub identity was never recorded.
     */
    public static function resolveFromGitHub(?int $githubRepoId, string $fullName): ?self
    {
        if ($githubRepoId !== null && $githubRepoId > 0) {
            $byId = self::where('github_repo_id', $githubRepoId)->first();

            if ($byId !== null) {
                return $byId;
            }
        }

        if ($fullName === '') {
            return null;
        }

        $byName = self::where('github_full_name', $fullName)->first()
            ?? self::whereNull('github_full_name')->where('slug', $fullName)->first()
            ?? self::findBySlugOrAlias($fullName);

        // A name match only counts when the payload's immutable id agrees: after a rename, a new GitHub
        // repository can take the old name, and its webhooks must not reach the renamed repository.
        if ($byName !== null && $githubRepoId !== null && $githubRepoId > 0 && $byName->github_repo_id !== null && (int) $byName->github_repo_id !== $githubRepoId) {
            return null;
        }

        return $byName;
    }

    /**
     * The installation of the GitHub App that reaches this repository, by its GitHub name or slug: the one of a personal
     * account, or `$default`, which is the one in the config.
     */
    public static function installationIdFor(string $fullName, ?int $default = null): int
    {
        $personal = self::query()->withoutVisibilityScope()
            ->whereNotNull('github_installation_id')
            ->where(fn (Builder $match) => $match->where('github_full_name', $fullName)->orWhere('slug', $fullName))
            ->value('github_installation_id');

        return (int) ($personal ?? $default ?? config('yak.channels.github.installation_id'));
    }

    /**
     * Whether anyone on the internet can read this repository, by the stored value only.
     * An unknown value counts as public; the workspace has no GitHub repository and never does.
     */
    public function isPublicOnGitHub(): bool
    {
        if ($this->is_workspace) {
            return false;
        }

        return $this->github_visibility === null || $this->github_visibility === GitHubVisibility::Public;
    }

    /** Whether GitHub said that the repository is public. An unknown repository or visibility is not enough. */
    public static function isKnownPublic(string $slug): bool
    {
        return self::query()->where('slug', $slug)->first()?->github_visibility === GitHubVisibility::Public;
    }

    /**
     * Whether Yak has not learned the visibility yet, so that the limits of a public repo apply without GitHub saying public.
     */
    public function isVisibilityUnknown(): bool
    {
        return ! $this->is_workspace && $this->github_visibility === null;
    }

    /**
     * Whether a pull request in the repository named by slug or GitHub name is public. Names are compared without
     * regard to case. A repository that Yak does not know counts as public. A name that fits several repositories
     * (a slug of one, the GitHub name of another) counts as public when any of them is.
     */
    public static function isPublicByName(string $slugOrFullName): bool
    {
        $name = mb_strtolower($slugOrFullName);
        $repositories = self::query()->whereRaw('lower(slug) = ?', [$name])->orWhereRaw('lower(github_full_name) = ?', [$name])->get();

        return $repositories->isEmpty() || $repositories->contains(fn (self $repository): bool => $repository->isPublicOnGitHub());
    }

    /**
     * The names among `$slugs`, as given, of public repositories, found with one query. Names are compared without
     * regard to case. A name without a repository counts as public; the workspace never counts.
     *
     * @param  array<int, string>  $slugs
     * @return list<string>
     */
    public static function publicAmongSlugs(array $slugs): array
    {
        $slugs = array_values(array_unique($slugs));
        $lowered = array_map('mb_strtolower', $slugs);
        $rows = self::query()->whereIn(DB::raw('lower(slug)'), $lowered)->get();
        $known = $rows->map(fn (self $repository): string => mb_strtolower($repository->slug))->all();
        $public = $rows->filter(fn (self $repository): bool => $repository->isPublicOnGitHub())->map(fn (self $repository): string => mb_strtolower($repository->slug))->all();

        return array_values(array_filter($slugs, fn (string $slug): bool => $slug !== self::WORKSPACE_SLUG && (in_array(mb_strtolower($slug), $public, true) || (! in_array(mb_strtolower($slug), $known, true)))));
    }

    public function githubUrl(): ?string
    {
        if (! $this->git_url) {
            return null;
        }

        return rtrim((string) preg_replace('/\.git$/', '', (string) $this->git_url), '/');
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function setupTask(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'setup_task_id');
    }

    /**
     * The setup task still building this repository's template, if any. A repository
     * runs one setup at a time, so callers that want a setup reuse this one. Any active
     * setup task of the repository counts, not only the one `setup_task_id` names, because
     * a retried older setup task is not the one the repository points at.
     */
    public function inFlightSetupTask(): ?YakTask
    {
        return YakTask::withoutGlobalScopes()
            ->where('repo', $this->slug)
            ->where('mode', TaskMode::Setup)
            ->whereIn('status', TaskStatus::activeValues())
            ->latest('id')
            ->first();
    }

    /**
     * The person who owns tasks on this repository that no human started
     * (Sentry alerts, CI scans, setup runs).
     *
     * @return BelongsTo<User, $this>
     */
    public function defaultResponsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'default_responsible_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvalChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_changed_by_user_id');
    }

    /**
     * @return HasMany<YakTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(YakTask::class, 'repo', 'slug');
    }

    /**
     * @return HasMany<BranchDeployment, $this>
     */
    public function branchDeployments(): HasMany
    {
        return $this->hasMany(BranchDeployment::class);
    }

    /**
     * @return HasMany<PreviewRepair, $this>
     */
    public function previewRepairs(): HasMany
    {
        return $this->hasMany(PreviewRepair::class);
    }
}
