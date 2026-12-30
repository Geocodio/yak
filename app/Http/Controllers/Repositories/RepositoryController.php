<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\DispatchRepositorySetupTask;
use App\Channels\Sentry\SentryPolicy;
use App\Enums\RepositoryPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\SaveRepositoryRequest;
use App\Http\Resources\RepositorySettingsData;
use App\Http\Resources\RepositorySummaryData;
use App\Jobs\Repositories\RefreshRepositoryVisibilityJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Remote\ActionRuns;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryConnectLink;
use App\Services\Repositories\RepositoryPeople;
use App\Support\ListArrangement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class RepositoryController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Repositories/Index', [
            'repositories' => fn () => $this->repositoryRows($request->user() ?? abort(401)),
            'arrangement' => ListArrangement::for($request->user(), 'repositories'),
        ]);
    }

    public function create(Request $request, InstallationRepositories $installation, RepositoryConnectLink $link): Response
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        return Inertia::render('Repositories/Create', [
            'options' => fn () => RepositorySettingsData::options(),
            // Only a Yak admin links Sentry projects, so nobody else is told their names.
            'sentryProjects' => fn (): array => RepositorySettingsData::sentryProjects($request->user()),
            'docsLinks' => RepositorySettingsData::docsLinks(),
            'prefill' => $link->prefill($request),
            'currentUserId' => (string) $request->user()?->id,
            'installationUrl' => $installationId ? "https://github.com/settings/installations/{$installationId}" : null,
            // Slugs of the repositories a partly failed batch did create, flashed by the bulk store.
            'added' => (array) $request->session()->get('added', []),
            'catalog' => fn (): array => $installation->catalog($request->user() ?? abort(401)),
        ]);
    }

    public function store(SaveRepositoryRequest $request, DispatchRepositorySetupTask $dispatchSetup, RepositoryConnectLink $link, RepositoryPeople $people): RedirectResponse
    {
        $validated = $request->validated();

        $user = $request->user() ?? abort(401);
        $offered = $request->offered();
        $selectedGithubRepo = $offered['full_name'];

        $path = '/home/yak/repos/' . str($validated['name'])->slug();

        if ($validated['is_default'] ?? false) {
            Repository::query()->withoutVisibilityScope()->where('is_default', true)->update(['is_default' => false]);
        }

        $repository = Repository::create([
            ...$this->repositoryDataFromRequest($validated, $selectedGithubRepo, $path),
            'github_full_name' => $selectedGithubRepo,
            'github_repo_id' => $offered['id'],
            'github_installation_id' => $offered['installation_id'],
        ]);

        $people->rememberAdder($repository, $user, RepositoryPermission::from($offered['permission']));
        SyncRepositoryPeopleJob::dispatch($repository->id);
        RefreshRepositoryVisibilityJob::dispatch($repository->id);

        $dispatchSetup($repository, $user);

        $this->queueSentryWork($repository, [], $repository->sentry_policy);

        if (($validated['pr_review_enabled'] ?? false) && ($validated['apply_to_open_prs'] ?? false)) {
            $this->queueReviewOfOpenPullRequests($repository, $request->user());
        }

        return $link->redirectAfterStore($request, $repository);
    }

    public function edit(Request $request, Repository $repository): Response
    {
        return Inertia::render('Repositories/Settings/General', RepositorySettingsData::section($repository, 'general', $request->user()));
    }

    public function update(SaveRepositoryRequest $request, Repository $repository): RedirectResponse
    {
        $validated = $request->validated();

        if ($validated['is_default'] ?? false) {
            Repository::query()->withoutVisibilityScope()->where('is_default', true)->where('id', '!=', $repository->id)->update(['is_default' => false]);
        }

        $wasEnabled = (bool) $repository->pr_review_enabled;

        $data = $this->attributesFromRequest($validated);

        if (! empty($validated['manifest'])) {
            $data['preview_manifest'] = [
                'port' => $validated['manifest']['port'],
                'health_probe_path' => $validated['manifest']['health_probe_path'],
                'cold_start' => $validated['manifest']['cold_start'] ?? '',
                'checkout_refresh' => $validated['manifest']['checkout_refresh'] ?? '',
                'wake_timeout_seconds' => $validated['manifest']['wake_timeout_seconds'] ?? 120,
            ];
        }

        $previousProjects = $repository->sentry_projects ?? [];
        $previousPolicy = $repository->sentry_policy;
        $previousIsActive = $repository->is_active;

        $repository->update($data);

        if ($repository->sentry_policy !== $previousPolicy) {
            app(BuiltInAutomations::class)->syncSentryRepositoryLimit($repository);
        }

        $this->queueSentryWork($repository, $previousProjects, $previousPolicy, $previousIsActive);

        RefreshRepositoryVisibilityJob::dispatch($repository->id);

        if (($validated['pr_review_enabled'] ?? false) && ! $wasEnabled && ($validated['apply_to_open_prs'] ?? false)) {
            $this->queueReviewOfOpenPullRequests($repository, $request->user());
        }

        return back()->with('success', 'Saved.');
    }

    public function destroy(Repository $repository): RedirectResponse
    {
        if (! RepositorySettingsData::canDelete($repository)) {
            return redirect()->route('repos.edit', $repository)->with('error', 'Cannot delete a repository with tasks.');
        }

        $repository->delete();

        return redirect()->route('repos')->with('success', 'Repository deleted.');
    }

    private function queueReviewOfOpenPullRequests(Repository $repository, ?User $user): void
    {
        $run = ActionRuns::startAndDispatch($repository, ReviewOpenPullRequestsJob::KIND, $user, fn (ActionRun $run) => ReviewOpenPullRequestsJob::dispatch($run->id));
    }

    /**
     * Queues the Sentry work that a save calls for. Sentry itself is never called in the request.
     *
     * @param  array<int, string>  $previousProjects
     * @param  array<string, mixed>|null  $previousPolicy
     */
    private function queueSentryWork(Repository $repository, array $previousProjects, ?array $previousPolicy, ?bool $previousIsActive = null): void
    {
        $projects = $repository->sentry_projects ?? [];

        if ($projects === $previousProjects && $repository->sentry_policy === $previousPolicy && ($previousIsActive ?? $repository->is_active) === $repository->is_active) {
            return;
        }

        SyncSentryAlertsJob::dispatch($repository->id);

        if (array_diff($projects, $previousProjects) !== []) {
            SweepSentryBacklogJob::dispatch($repository->id);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function repositoryRows(User $viewer): array
    {
        $people = app(RepositoryPeople::class);
        $cutoff = now()->subDays(30);

        $reviewCounts = PrReview::query()
            ->where('submitted_at', '>=', $cutoff)
            ->selectRaw('repo, COUNT(*) as count')
            ->groupBy('repo')
            ->pluck('count', 'repo');

        $repos = Repository::query()->selectable()
            ->with(['configFiles', 'dataset'])
            ->withCount([
                'tasks',
                'tasks as tasks_recent_count' => fn ($query) => $query->where('created_at', '>=', now()->subDays(7)),
            ])
            ->orderByDesc('is_active')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return $repos
            ->map(fn (Repository $repo): array => RepositorySummaryData::from($repo, (int) ($reviewCounts[$repo->slug] ?? 0), $people->permission($viewer, $repo) ?? RepositoryPermission::Read, $viewer))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function repositoryDataFromRequest(array $validated, string $slug, string $path): array
    {
        return [
            'slug' => $slug,
            'name' => $validated['name'],
            'description' => ($validated['description'] ?? '') !== '' ? $validated['description'] : null,
            'agent_instructions' => trim((string) ($validated['agent_instructions'] ?? '')) !== '' ? $validated['agent_instructions'] : null,
            'git_url' => $validated['git_url'],
            'path' => $path,
            'default_branch' => $validated['default_branch'],
            'public_site_url' => ($validated['public_site_url'] ?? '') !== '' ? $validated['public_site_url'] : null,
            'is_active' => $validated['is_active'] ?? true,
            'is_default' => $validated['is_default'] ?? false,
            'default_responsible_user_id' => $validated['default_responsible_user_id'] ?? null,
            'ci_system' => $validated['ci_system'],
            'sentry_projects' => $this->sentryProjectsFrom($validated['sentry_projects'] ?? null),
            'sentry_policy' => SentryPolicy::overrides($validated['sentry_policy'] ?? []),
            'pr_review_enabled' => $validated['pr_review_enabled'] ?? false,
            'pr_review_path_excludes' => $validated['path_excludes'] ?? null,
            'deployments_enabled' => $validated['deployments_enabled'] ?? false,
            ...(array_key_exists('preview_repair_enabled', $validated) ? ['preview_repair_enabled' => (bool) $validated['preview_repair_enabled']] : []),
            ...(array_key_exists('preview_notes_policy_rewrite_enabled', $validated) ? ['preview_notes_policy_rewrite_enabled' => (bool) $validated['preview_notes_policy_rewrite_enabled']] : []),
        ];
    }

    /**
     * Only the keys present in the request become attributes, so a section
     * save leaves every other column untouched.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributesFromRequest(array $validated): array
    {
        $attributes = Arr::only($validated, [
            'slug', 'name', 'git_url', 'path', 'default_branch', 'ci_system', 'is_active', 'is_default',
            'default_responsible_user_id', 'pr_review_enabled', 'deployments_enabled',
            'preview_repair_enabled', 'preview_notes_policy_rewrite_enabled',
        ]);

        foreach (['description', 'public_site_url'] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = ($validated[$key] ?? '') !== '' ? $validated[$key] : null;
            }
        }

        if (array_key_exists('sentry_projects', $validated)) {
            $attributes['sentry_projects'] = $this->sentryProjectsFrom($validated['sentry_projects']);
        }

        if (array_key_exists('sentry_policy', $validated)) {
            $attributes['sentry_policy'] = SentryPolicy::overrides($validated['sentry_policy'] ?? []);
        }

        if (array_key_exists('agent_instructions', $validated)) {
            $attributes['agent_instructions'] = trim((string) $validated['agent_instructions']) !== '' ? $validated['agent_instructions'] : null;
        }

        if (array_key_exists('path_excludes', $validated)) {
            $attributes['pr_review_path_excludes'] = $validated['path_excludes'];
        }

        return $attributes;
    }

    /**
     * @param  array<int, mixed>|null  $slugs
     * @return array<int, string>|null
     */
    private function sentryProjectsFrom(?array $slugs): ?array
    {
        $cleaned = array_values(array_unique(array_filter(array_map(fn (mixed $slug): string => trim((string) $slug), $slugs ?? []), fn (string $slug): bool => $slug !== '')));

        return $cleaned === [] ? null : $cleaned;
    }
}
