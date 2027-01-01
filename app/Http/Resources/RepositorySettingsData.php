<?php

namespace App\Http\Resources;

use App\Channels\Sentry\SentryIssueIntake;
use App\Channels\Sentry\SentryPolicy;
use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\RepositorySettings;
use App\Enums\TaskMode;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use App\Support\Docs;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Shapes the sectioned repository settings pages. The docblocks below are the
 * source of truth for the TypeScript types in `resources/js/types/repositorySettings.ts`.
 *
 * Every section page receives `header` ({@see self::header()}) and `yakConfig`
 * (a `Fetched` {@see YakConfigData}), plus the props of its
 * own section:
 *
 * - general: `{repository: {slug, name, description, agentInstructions, gitUrl, path, defaultBranch, publicSiteUrl, isActive, isDefault, defaultResponsibleUserId, ciSystem, sentryProjects: list<string>, sentryPolicy: {minimumLevel, eventCount, window, dailyLimit, includeBacklog} each null when it follows the default, prReviewEnabled, githubFullName, githubUrl, githubNameDiverged}, options: {ciSystems, users, defaultPathExcludes}, sentryProjects: Fetched<list<{value, label, linkedTo}>>, publicLimits: ?{@see PublicRepoLimitsData::for()}, sentryDefaults: {@see SentryPolicy::global()} values, sentryAlerts: list<{projectSlug, status: 'pending'|'active'|'failed'|'disabled', error: ?string}>, sentryToday: {started: int, waiting: null}, sandbox: {snapshot, baseVersion, latestBaseVersion}, docsLinks, shadowDays: int, concernsPullRequest: Fetched<{pullRequest: ?{number, url}}>}`
 * - review: `{repository: {slug, defaultBranch, prReviewEnabled, pathExcludes}, options, docsLinks, coOwnerGate: Fetched<CoOwnerGateStatus>, requiredChecks: Fetched<{present, names}>}`
 * - previews: `{repository: {slug, deploymentsEnabled, previewRepairEnabled, previewNotesPolicyRewriteEnabled?}, manifest: {port, healthProbePath, coldStart, checkoutRefresh, wakeTimeoutSeconds}, runningPreviews: int, docsLinks}`
 * - sandbox: `{repository: {slug}, sandbox: {snapshot, baseVersion, latestBaseVersion}, setupHistory: list<{status, id, url, startedAgo, duration}>, stats: {tasks, tasks7d, reviews30d}, docsLinks}`
 * - dataset: `{dataset: {@see RepositoryDatasetData::for()}, canApprove: bool, datasetDocs: array{overview: string, setUp: string, approve: string, status: string, failed: string}}`
 * - accounts: `{repository: {slug}, claudeAccounts: RepositoryClaudeAccountData}`
 * - danger: `{repository: {slug, name, isActive}, canDelete: bool, deleteBlockedReason: ?string}`
 *
 * `options.users` and `ciSystems` are `{value, label}` lists. Each `sentryProjects` entry adds `linkedTo`, the name of another repository that already links the project.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 */
final class RepositorySettingsData
{
    /** @var array<string, string> */
    public const SECTIONS = [
        'general' => 'General',
        'review' => 'Yak check',
        'approvals' => 'Auto-approval',
        'previews' => 'Previews',
        'sandbox' => 'Sandbox',
        'dataset' => 'Dataset',
        'runs' => 'Runs',
        'accounts' => 'Accounts',
        'danger' => 'Danger zone',
    ];

    /**
     * @return array{id: int, slug: string, name: string, githubUrl: ?string, isPublic: bool, isVisibilityUnknown: bool, isActive: bool, canEdit: bool, prReviewEnabled: bool, deploymentsEnabled: bool, needsDatasetApproval: bool, approval: array{level: int, mode: 'off'|'shadow'|'enforce'}, configDocsUrl: string, sections: array<int, array{slug: string, label: string, url: string}>}
     */
    public static function header(Repository $repository): array
    {
        return [
            'id' => $repository->id,
            'slug' => $repository->slug,
            'name' => $repository->name,
            'githubUrl' => $repository->githubUrl(),
            'isPublic' => $repository->isPublicOnGitHub(),
            'isVisibilityUnknown' => $repository->isVisibilityUnknown(),
            'isActive' => (bool) $repository->is_active,
            'canEdit' => Gate::allows('manageRepository', $repository),
            'prReviewEnabled' => (new RepositorySettings($repository, app(RepositoryConfig::class)->fromStorage($repository)))->reviewEnabled(),
            'deploymentsEnabled' => (bool) $repository->deployments_enabled,
            'needsDatasetApproval' => RepositoryDatasetData::needsApproval($repository, Auth::user()),
            'approval' => [
                'level' => $repository->approvalLevel(),
                'mode' => $repository->approvalMode(),
            ],
            'configDocsUrl' => Docs::url('repositories.config'),
            'sections' => collect(self::SECTIONS)
                ->map(fn (string $label, string $slug): array => [
                    'slug' => $slug,
                    'label' => $label,
                    'url' => self::sectionUrl($repository, $slug),
                ])
                ->values()
                ->all(),
        ];
    }

    public static function sectionUrl(Repository $repository, string $section): string
    {
        return match ($section) {
            'general' => route('repos.edit', $repository),
            'approvals' => route('repos.approvals.show', $repository),
            'runs' => route('repos.runs.index', $repository),
            default => route('repos.settings.show', ['repository' => $repository, 'section' => $section]),
        };
    }

    /**
     * The `.yak/` file strip shown on every section, read from GitHub in the background, and the action runs
     * the strip and the section's buttons report.
     *
     * @return array<string, mixed>
     */
    public static function yakConfigProp(Repository $repository): array
    {
        return ['yakConfig' => RepositoryRemoteReads::yakConfig($repository), 'actionRuns' => self::actionRuns($repository)];
    }

    /**
     * Props of one section page, including `header` and the deferred `yakConfig`.
     *
     * @return array<string, mixed>
     */
    public static function section(Repository $repository, string $section, ?User $user = null): array
    {
        $props = match ($section) {
            'general' => [
                'repository' => fn () => self::repositoryData($repository, [
                    'slug', 'name', 'description', 'agentInstructions', 'gitUrl', 'path', 'defaultBranch',
                    'publicSiteUrl', 'isActive', 'isDefault', 'defaultResponsibleUserId', 'ciSystem',
                    'sentryProjects', 'sentryPolicy', 'prReviewEnabled', 'githubFullName', 'githubUrl', 'githubNameDiverged',
                ]),
                'sentryDefaults' => fn () => SentryPolicy::global()->values,
                'sentryAlerts' => fn () => $repository->sentryAlerts()->orderBy('project_slug')->get()->map(fn (SentryAlert $alert): array => ['projectSlug' => $alert->project_slug, 'status' => $alert->status, 'error' => $alert->error])->all(),
                'sentryToday' => fn () => ['started' => app(SentryIssueIntake::class)->startedToday($repository), 'waiting' => null],
                'options' => fn () => self::options(),
                'publicLimits' => fn (): ?array => $repository->isPublicOnGitHub() ? PublicRepoLimitsData::for($repository->slug, $user) : null,
                'sandbox' => fn () => self::sandboxData($repository),
                'docsLinks' => self::docsLinks(),
                'shadowDays' => fn () => self::shadowDays($repository),
                'concernsPullRequest' => fn (): array => RepositoryRemoteReads::concernsPullRequest($repository),
                'sentryProjects' => fn (): array => self::sentryProjects($user, $repository),
            ],
            'review' => [
                'repository' => fn () => self::repositoryData($repository, [
                    'slug', 'defaultBranch', 'prReviewEnabled', 'pathExcludes',
                ]),
                'options' => fn () => self::options(['defaultPathExcludes']),
                'deepReview' => fn (): array => DeepReviewSettingsData::for($repository),
                'canManage' => fn (): bool => Gate::allows('manageRepository', $repository),
                'docsLinks' => self::docsLinks(),
                'coOwnerGate' => fn (): array => RepositoryRemoteReads::coOwnerGate($repository),
                'requiredChecks' => fn (): array => RepositoryRemoteReads::requiredChecks($repository),
            ],
            'previews' => [
                'repository' => fn () => self::repositoryData($repository, ['slug', 'deploymentsEnabled', 'previewRepairEnabled', ...(config('yak.threads.app_notes') ? ['previewNotesPolicyRewriteEnabled'] : [])]),
                'manifest' => fn () => self::manifestData($repository),
                'runningPreviews' => fn () => $repository->branchDeployments()->where('status', 'running')->count(),
                'docsLinks' => self::docsLinks(),
            ],
            'sandbox' => [
                'repository' => fn () => self::repositoryData($repository, ['slug']),
                'sandbox' => fn () => self::sandboxData($repository),
                'setupHistory' => fn () => self::setupHistory($repository),
                'stats' => fn () => self::stats($repository),
                'docsLinks' => self::docsLinks(),
            ],
            'dataset' => [
                'dataset' => fn (): array => RepositoryDatasetData::for($repository, $user),
                'canApprove' => $user?->isAdmin() === true && Gate::allows('manageRepository', $repository),
                'datasetDocs' => [
                    'overview' => Docs::url('datasets'),
                    'setUp' => Docs::url('datasets.set-up'),
                    'approve' => Docs::url('datasets.approve'),
                    'status' => Docs::url('datasets.status'),
                    'failed' => Docs::url('datasets.failed'),
                ],
            ],
            'accounts' => [
                'repository' => fn () => self::repositoryData($repository, ['slug']),
                'claudeAccounts' => fn () => RepositoryClaudeAccountData::forRepository($repository, $user ?? abort(401)),
            ],
            'danger' => [
                'repository' => fn () => self::repositoryData($repository, ['slug', 'name', 'isActive']),
                'canDelete' => fn () => self::canDelete($repository),
                'deleteBlockedReason' => fn () => self::canDelete($repository)
                    ? null
                    : 'This repository has tasks and cannot be deleted. Deactivate it instead.',
            ],
            default => throw new \InvalidArgumentException("Unknown repository settings section [{$section}]."),
        };

        return [
            'header' => self::header($repository),
            ...$props,
            ...self::yakConfigProp($repository),
        ];
    }

    /**
     * The latest config migration and open-PR review runs, while pending or finished in the last 10 minutes.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function actionRuns(Repository $repository): array
    {
        return ActionRunData::forKinds($repository, [OpenConfigMigrationPullRequestJob::KIND, ReviewOpenPullRequestsJob::KIND], 10);
    }

    /**
     * @return array{guide: string, config: string, adding: string, setup: string, claudeMd: string, routing: string, prReview: string, refresh: string, rerunSetup: string, previews: string}
     */
    public static function docsLinks(): array
    {
        return [
            'guide' => Docs::url('repositories'),
            'config' => Docs::url('repositories.config'),
            'adding' => Docs::url('repositories.adding'),
            'setup' => Docs::url('repositories.setup'),
            'claudeMd' => Docs::url('repositories.claude-md'),
            'routing' => Docs::url('repositories.routing'),
            'prReview' => Docs::url('repositories.pr-review'),
            'refresh' => Docs::url('repositories.refresh'),
            'rerunSetup' => Docs::url('repositories.rerun-setup'),
            'previews' => Docs::url('previews'),
        ];
    }

    /**
     * The requested repository fields. Each one is computed only when asked
     * for, so a section pays for nothing it does not show.
     *
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    public static function repositoryData(Repository $repository, array $keys): array
    {
        $fields = [
            'slug' => fn () => $repository->slug,
            'name' => fn () => $repository->name,
            'description' => fn () => $repository->description,
            'agentInstructions' => fn () => $repository->agent_instructions,
            'gitUrl' => fn () => $repository->git_url,
            'path' => fn () => $repository->path,
            'defaultBranch' => fn () => $repository->default_branch,
            'publicSiteUrl' => fn () => $repository->public_site_url,
            'isActive' => fn () => $repository->is_active,
            'isDefault' => fn () => $repository->is_default,
            'defaultResponsibleUserId' => fn () => $repository->default_responsible_user_id,
            'ciSystem' => fn () => $repository->ci_system,
            'sentryProjects' => fn () => $repository->sentry_projects ?? [],
            'sentryPolicy' => fn () => SentryPolicy::overridesOf($repository),
            'prReviewEnabled' => fn () => (bool) $repository->pr_review_enabled,
            'deploymentsEnabled' => fn () => (bool) $repository->deployments_enabled,
            'previewRepairEnabled' => fn () => (bool) $repository->preview_repair_enabled,
            'previewNotesPolicyRewriteEnabled' => fn () => (bool) $repository->preview_notes_policy_rewrite_enabled,
            'pathExcludes' => fn () => $repository->pr_review_path_excludes,
            'githubFullName' => fn () => $repository->github_full_name,
            'githubUrl' => fn () => $repository->githubUrl(),
            'githubNameDiverged' => fn () => $repository->github_full_name !== $repository->slug,
        ];

        return collect($keys)->mapWithKeys(fn (string $key): array => [$key => $fields[$key]()])->all();
    }

    /**
     * @param  array<int, string>|null  $only  Option groups to build, all when null.
     * @return array{ciSystems?: array<int, array{value: string, label: string}>, defaultPathExcludes?: array<int, string>, users?: array<int, array{value: string, label: string}>}
     */
    public static function options(?array $only = null): array
    {
        $options = [
            'ciSystems' => fn () => [
                ['value' => 'none', 'label' => 'None'],
                ['value' => 'github_actions', 'label' => 'GitHub Actions'],
                ['value' => 'drone', 'label' => 'Drone'],
            ],
            'users' => fn () => User::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $user): array => ['value' => (string) $user->id, 'label' => $user->name])
                ->all(),
            'defaultPathExcludes' => fn () => config('yak.pr_review.default_path_excludes'),
        ];

        return collect($only ?? array_keys($options))->mapWithKeys(fn (string $key): array => [$key => $options[$key]()])->all();
    }

    /**
     * @return array{port: int, healthProbePath: string, coldStart: string, checkoutRefresh: string, wakeTimeoutSeconds: int}
     */
    public static function manifestData(Repository $repository): array
    {
        $manifest = $repository->preview_manifest ?? [];

        return [
            'port' => PreviewManifest::fromArray($manifest)->defaultPort(),
            'healthProbePath' => (string) ($manifest['health_probe_path'] ?? '/'),
            'coldStart' => (string) ($manifest['cold_start'] ?? ''),
            'checkoutRefresh' => (string) ($manifest['checkout_refresh'] ?? ''),
            'wakeTimeoutSeconds' => (int) ($manifest['wake_timeout_seconds'] ?? 120),
        ];
    }

    /**
     * @return array{snapshot: ?string, baseVersion: ?int, latestBaseVersion: int}
     */
    public static function sandboxData(Repository $repository): array
    {
        return [
            'snapshot' => $repository->sandbox_snapshot,
            'baseVersion' => $repository->sandbox_base_version,
            'latestBaseVersion' => (int) config('yak.sandbox.base_version', 1),
        ];
    }

    /**
     * @return array<int, array{status: string, id: string, url: string, startedAgo: string, duration: string}>
     */
    public static function setupHistory(Repository $repository): array
    {
        return YakTask::query()
            ->where('repo', $repository->slug)
            ->where('mode', TaskMode::Setup)
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (YakTask $task): array => [
                'status' => $task->status->value,
                'id' => (string) $task->external_id,
                'url' => route('repos.runs.show', [$repository, $task]),
                'startedAgo' => $task->created_at?->diffForHumans() ?? '—',
                'duration' => self::formatDuration($task->duration_ms),
            ])
            ->all();
    }

    /**
     * @return array{tasks: int, tasks7d: int, reviews30d: int}
     */
    public static function stats(Repository $repository): array
    {
        return [
            'tasks' => $repository->tasks()->count(),
            'tasks7d' => $repository->tasks()->where('created_at', '>=', now()->subDays(7))->count(),
            'reviews30d' => PrReview::query()
                ->where('repo', $repository->slug)
                ->where('submitted_at', '>=', now()->subDays(30))
                ->count(),
        ];
    }

    /**
     * Whole days since the oldest review recorded in shadow or enforce mode at
     * a level above 1, 0 when there is none. Looks back 90 days.
     */
    public static function shadowDays(Repository $repository): int
    {
        $oldest = PrReview::query()
            ->where('repo', $repository->slug)
            ->where('created_at', '>=', now()->subDays(90))
            ->whereIn('risk_assessment->mode', ['shadow', 'enforce'])
            ->where('risk_assessment->level', '>=', 2)
            ->oldest('created_at')
            ->value('created_at');

        return $oldest === null ? 0 : (int) Carbon::parse($oldest)->diffInDays(now(), true);
    }

    public static function canDelete(Repository $repository): bool
    {
        return $repository->tasks()->withoutVisibilityScope()->doesntExist();
    }

    private static function formatDuration(?int $durationMs): string
    {
        if ($durationMs === null || $durationMs === 0) {
            return '—';
        }

        $minutes = (int) round($durationMs / 60000);

        if ($minutes < 1) {
            return '1m';
        }

        if ($minutes >= 60) {
            $hours = intdiv($minutes, 60);
            $remainingMinutes = $minutes % 60;

            return $remainingMinutes > 0 ? "{$hours}h {$remainingMinutes}m" : "{$hours}h";
        }

        return "{$minutes}m";
    }

    /**
     * The projects of the whole Sentry organization, so only an admin reads their names. Nobody else can link one.
     *
     * @return array{state: string, data: mixed, updatedAt: string|null, error: string|null}
     */
    public static function sentryProjects(?User $user, ?Repository $current = null): array
    {
        return $user?->isAdmin() === true
            ? self::withLinkedTo(RepositoryRemoteReads::sentryProjects($user), $current)
            : ['state' => 'ready', 'data' => [], 'updatedAt' => null, 'error' => null];
    }

    /**
     * Adds to each Sentry project the name of another repository that already links it. Reads only the database, so
     * the Sentry list itself stays a background read.
     *
     * @param  FetchedData  $projects
     * @return FetchedData
     */
    public static function withLinkedTo(array $projects, ?Repository $current = null): array
    {
        if (! is_array($projects['data'])) {
            return $projects;
        }

        $currentId = $current?->id;

        // A repository that this person cannot open still blocks the project, without its name.
        $visibleNames = Repository::query()->pluck('name', 'id');
        $linkedTo = Repository::query()->withoutVisibilityScope()->whereNotNull('sentry_projects')
            ->when($currentId !== null, fn ($query) => $query->where('id', '!=', $currentId))
            ->get(['id', 'sentry_projects'])
            ->flatMap(fn (Repository $other): array => array_fill_keys($other->sentry_projects ?? [], $visibleNames[$other->id] ?? 'another repository'))
            ->all();

        $projects['data'] = array_map(fn (array $project): array => [...$project, 'linkedTo' => $linkedTo[$project['value']] ?? null], $projects['data']);

        return $projects;
    }
}
