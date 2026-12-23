<?php

namespace App\Http\Controllers\Deployments;

use App\DataTransferObjects\PreviewApp;
use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Http\Controllers\Controller;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Models\Repository;
use App\Support\DeploymentPresentation;
use App\Support\HibernationDuration;
use App\Support\ListArrangement;
use App\Support\ListFilter;
use App\Support\LoadedPages;
use App\Support\PreviewHost;
use App\Support\ReleaseBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollProp;

class DeploymentController extends Controller
{
    /** @var list<DeploymentStatus> The order of the status groups and of the status filter. */
    private const array STATUS_ORDER = [DeploymentStatus::Running, DeploymentStatus::Starting, DeploymentStatus::Pending, DeploymentStatus::Failed, DeploymentStatus::Hibernated, DeploymentStatus::Destroying, DeploymentStatus::Destroyed];

    public function index(Request $request): Response
    {
        $picked = ListFilter::values($request, 'status');
        $filters = [
            // `active` leaves out the previews that are gone; `all` keeps them.
            'scope' => in_array('all', $picked, true) ? 'all' : 'active',
            'status' => array_values(array_intersect($picked, array_column(DeploymentStatus::cases(), 'value'))),
            'repo' => ListFilter::values($request, 'repo'),
            'sort' => $request->input('sort') === 'branch' ? 'branch' : 'last_accessed',
        ];
        $arrangement = ListArrangement::for($request->user(), 'deployments');

        return Inertia::render('Deployments/Index', [
            'deployments' => fn () => $this->paginatedDeployments($filters, ListArrangement::levels($arrangement), $request),
            'filters' => [
                ...$filters,
                'options' => fn () => [
                    'statuses' => array_map(fn (DeploymentStatus $status): array => ['value' => $status->value, 'label' => DeploymentPresentation::label($status)], self::STATUS_ORDER),
                    'repos' => Repository::query()->whereIn('id', BranchDeployment::query()->select('repository_id'))->orderBy('slug')->pluck('slug')->all(),
                ],
            ],
            'arrangement' => $arrangement,
        ]);
    }

    public function show(Request $request, BranchDeployment $deployment): Response
    {
        $deployment->load('repository');

        // The phone's web view only reads: the cards of these props are hidden there, so they are never sent.
        $controls = Auth::getDefaultDriver() === 'app-embed' ? [] : [
            'hibernation' => fn () => $this->hibernationData($deployment),
            'manifest' => fn () => Gate::allows('manageRepository', $deployment->repository) ? $this->manifestData($deployment) : null,
            'shareLink' => fn () => $this->shareLinkData($deployment),
            'mintedUrl' => fn () => $request->session()->get('mintedUrl'),
        ];

        return Inertia::render('Deployments/Show', [
            'deployment' => fn () => $this->deploymentData($deployment),
            'apps' => fn () => $this->appsData($deployment, $controls === [] ? null : $request->session()->get('mintedToken')),
            ...$controls,
            'logs' => fn () => $this->recentLogs($deployment),
            'pollInterval' => fn () => $this->pollInterval($deployment),
        ]);
    }

    /**
     * @param  array{scope: 'active'|'all', status: list<string>, repo: list<string>, sort: 'branch'|'last_accessed'}  $filters
     * @param  list<string>  $groups
     * @return ScrollProp<LengthAwarePaginator<int, array{id: string, repoSlug: string, branch: string, status: string, statusLabel: string, tone: string, hostname: string, lastAccessedAgo: ?string, longLived: bool, hibernatesAfter: string}>>
     */
    private function paginatedDeployments(array $filters, array $groups, Request $request): ScrollProp
    {
        $repositorySlug = Repository::query()->select('slug')->whereColumn('repositories.id', 'branch_deployments.repository_id');
        $query = BranchDeployment::query()
            ->with('repository')
            ->when($filters['status'] !== [], fn (Builder $query) => $query->whereIn('status', $filters['status']))
            ->when($filters['status'] === [] && $filters['scope'] === 'active', fn (Builder $query) => $query->whereNotIn('status', [DeploymentStatus::Destroying->value, DeploymentStatus::Destroyed->value]))
            ->when($filters['repo'] !== [], fn (Builder $query) => $query->whereHas('repository', fn (Builder $repository) => $repository->whereIn('slug', $filters['repo'])));

        foreach ($groups as $group) {
            if ($group === 'repo') {
                $query->orderBy($repositorySlug);
            } elseif ($group === 'status') {
                $cases = implode(' ', array_map(fn (int $place): string => "when ? then {$place}", array_keys(self::STATUS_ORDER)));
                $query->orderByRaw("case status {$cases} end", array_column(self::STATUS_ORDER, 'value'));
            }
        }

        $query = $filters['sort'] === 'branch' ? $query->orderBy('branch_name') : $query->orderByDesc('last_accessed_at');
        $deployments = LoadedPages::paginate($query->orderByDesc('id'), 25, $request);

        $deployments = $deployments->through(fn (BranchDeployment $deployment): array => [
            'id' => $deployment->public_id,
            'repoSlug' => $deployment->repository->slug,
            'branch' => $deployment->branch_name,
            'status' => $deployment->status->value,
            'statusLabel' => DeploymentPresentation::label($deployment->status),
            'tone' => DeploymentPresentation::tone($deployment->status),
            'hostname' => $deployment->hostname,
            'lastAccessedAgo' => $this->lastAccessedAgo($deployment),
            'longLived' => (bool) $deployment->long_lived,
            'hibernatesAfter' => HibernationDuration::humanize($deployment->effectiveIdleMinutes()),
        ]);

        return Inertia::scroll($deployments, metadata: LoadedPages::metadata($deployments, $request))->matchOn('data.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function deploymentData(BranchDeployment $deployment): array
    {
        return [
            'id' => $deployment->public_id,
            'hostname' => $deployment->hostname,
            'url' => "https://{$deployment->hostname}",
            'repoSlug' => $deployment->repository->slug,
            'branch' => $deployment->branch_name,
            'status' => $deployment->status->value,
            'statusLabel' => DeploymentPresentation::label($deployment->status),
            'tone' => DeploymentPresentation::tone($deployment->status),
            'commit' => $deployment->current_commit_sha !== null ? substr($deployment->current_commit_sha, 0, 10) : null,
            'commitUrl' => $deployment->current_commit_sha !== null
                ? "https://github.com/{$deployment->repository->github_full_name}/commit/{$deployment->current_commit_sha}"
                : null,
            'templateVersion' => $deployment->template_version,
            'repoTemplateVersion' => $deployment->repository->current_template_version,
            'lastAccessedAgo' => $this->lastAccessedAgo($deployment),
            'failure' => $deployment->status === DeploymentStatus::Failed ? $deployment->failure_reason : null,
        ];
    }

    /**
     * One entry per app: its URL, and its share URL while a freshly minted token is flashed. An app whose
     * hostname would not fit a DNS label needs a rebuild and has neither.
     *
     * @return list<array{name: string, url: ?string, shareUrl: ?string, isDefault: bool, needsRebuild: bool}>
     */
    private function appsData(BranchDeployment $deployment, mixed $mintedToken): array
    {
        $manifest = PreviewManifest::fromArray($deployment->preview_manifest ?? $deployment->repository->storedSettings()->previewManifest());
        $apps = $manifest->apps;
        usort($apps, fn (PreviewApp $left, PreviewApp $right): int => $right->isDefault <=> $left->isDefault);

        return array_map(function (PreviewApp $app) use ($deployment, $mintedToken): array {
            $appName = $app->isDefault ? null : $app->name;
            $fits = PreviewHost::appHostnameFits($deployment->hostname, $appName);
            $host = PreviewHost::appHostname($deployment->hostname, $appName);

            return [
                'name' => $app->name,
                'url' => $fits ? "https://{$host}" : null,
                'shareUrl' => $fits && is_string($mintedToken) ? "https://{$host}/_share/{$mintedToken}/" : null,
                'isDefault' => $app->isDefault,
                'needsRebuild' => ! $fits,
            ];
        }, $apps);
    }

    /**
     * Sub-minute access times read as "less than a minute ago" so polling does not tick through seconds.
     */
    private function lastAccessedAgo(BranchDeployment $deployment): ?string
    {
        if ($deployment->last_accessed_at === null) {
            return null;
        }

        if ($deployment->last_accessed_at->diffInSeconds(now(), absolute: true) < 60) {
            return 'less than a minute ago';
        }

        return $deployment->last_accessed_at->diffForHumans();
    }

    /**
     * @return array{longLived: bool, autoLongLived: bool, timeout: string, destroyDays: int}
     */
    private function hibernationData(BranchDeployment $deployment): array
    {
        return [
            'longLived' => (bool) $deployment->long_lived,
            'autoLongLived' => ReleaseBranch::matches($deployment->branch_name),
            'timeout' => HibernationDuration::toShorthand($deployment->effectiveIdleMinutes()),
            'destroyDays' => (int) config('yak.deployments.destroy_days'),
        ];
    }

    /**
     * @return array{port: int, healthProbePath: string, coldStart: string, checkoutRefresh: string, wakeTimeoutSeconds: int}
     */
    private function manifestData(BranchDeployment $deployment): array
    {
        $manifest = $deployment->preview_manifest ?? $deployment->repository->storedSettings()->previewManifest() ?? [];

        return [
            'port' => PreviewManifest::fromArray($manifest)->defaultPort(),
            'healthProbePath' => (string) ($manifest['health_probe_path'] ?? '/'),
            'coldStart' => (string) ($manifest['cold_start'] ?? ''),
            'checkoutRefresh' => (string) ($manifest['checkout_refresh'] ?? ''),
            'wakeTimeoutSeconds' => (int) ($manifest['wake_timeout_seconds'] ?? 120),
        ];
    }

    /**
     * @return array{active: bool, expiresAgo: ?string}|null
     */
    private function shareLinkData(BranchDeployment $deployment): ?array
    {
        if ($deployment->public_share_token_hash === null) {
            return null;
        }

        return [
            'active' => true,
            'expiresAgo' => $deployment->public_share_expires_at?->diffForHumans(),
        ];
    }

    /**
     * @return array<int, array{at: string, phase: ?string, message: string, output: string, error: bool}>
     */
    private function recentLogs(BranchDeployment $deployment): array
    {
        return $deployment->logs()
            ->with('chunks')
            ->latest('id')
            ->limit(200)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (DeploymentLog $log): array => [
                'at' => $log->created_at?->format('H:i:s') ?? '',
                'phase' => $log->phase,
                'message' => $log->message,
                'output' => $log->output(),
                'error' => $log->level === 'error',
            ])
            ->all();
    }

    /**
     * Faster polling while the deployment is actively transitioning so the
     * activity log feels responsive; back off on settled states.
     */
    private function pollInterval(BranchDeployment $deployment): int
    {
        return match ($deployment->status) {
            DeploymentStatus::Pending,
            DeploymentStatus::Starting,
            DeploymentStatus::Destroying => 2000,
            default => 15000,
        };
    }
}
