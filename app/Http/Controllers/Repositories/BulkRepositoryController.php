<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\DispatchRepositorySetupTask;
use App\Enums\RepositoryPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\BulkStoreRepositoriesRequest;
use App\Http\Requests\Repositories\RepositoryRules;
use App\Http\Resources\RepositorySetupProgressData;
use App\Jobs\FinishAddingRepositoryJob;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryConnectLink;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Adds several GitHub repositories in one request and shows how their setup is going.
 */
class BulkRepositoryController extends Controller
{
    public function __construct(private readonly RepositoryPeople $people) {}

    public function store(BulkStoreRepositoriesRequest $request, DispatchRepositorySetupTask $dispatchSetup, RepositoryConnectLink $link, InstallationRepositories $installation): RedirectResponse
    {
        $user = $request->user() ?? abort(403);
        $batch = $request->validated();
        $errors = [];
        $created = [];

        // Sequential on purpose: a Sentry project that an earlier item just linked fails the later item that wants it too.
        foreach (array_values($batch['repositories']) as $index => $item) {
            // The page leaves the CI system blank while its detection is still running; the finishing job detects it.
            $isCiBlank = blank($item['ci_system'] ?? null);
            $item['ci_system'] = $isCiBlank ? 'none' : $item['ci_system'];

            $offered = $installation->offeredTo($user, is_string($item['selected_github_repo'] ?? null) ? $item['selected_github_repo'] : '');
            $item['selected_github_repo_id'] = $offered['id'] ?? null;
            $item['github_installation_id'] = $offered['installation_id'] ?? null;
            $itemErrors = $this->itemErrors($item, $user, $offered !== null);

            if ($itemErrors !== []) {
                foreach ($itemErrors as $field => $message) {
                    $errors["repositories.{$index}.{$field}"] = $message;
                }

                continue;
            }

            $created[] = $this->create($item, $batch, $user, RepositoryPermission::from($offered['permission'] ?? RepositoryPermission::Read->value), $dispatchSetup, $isCiBlank);
        }

        if ($errors === []) {
            return $link->threadRedirect($request, count($created) === 1 ? "{$created[0]} is being set up. Yak continues the request when it is ready." : 'Your repositories are being set up. Yak continues the request when they are ready.')
                ?? redirect()->route('repos.adding', ['ids' => $created]);
        }

        return redirect()->route('repos.create', array_filter(['thread' => $batch['thread'] ?? null]))->withErrors($errors)->with('added', $created);
    }

    public function adding(Request $request): Response
    {
        $slugs = array_values(array_filter((array) $request->query('ids', []), 'is_string'));

        return Inertia::render('Repositories/Adding', [
            'repositories' => RepositorySetupProgressData::rows($slugs),
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, string> the first message per failing field
     */
    private function itemErrors(array $item, User $user, bool $isOffered): array
    {
        $fullName = is_string($item['selected_github_repo'] ?? null) ? $item['selected_github_repo'] : '';

        $validator = Validator::make($item, [
            ...RepositoryRules::fields(null),
            'selected_github_repo' => ['required', ...RepositoryRules::fields(null)['selected_github_repo']],
            'pr_review_enabled' => ['boolean'],
        ]);

        $errors = collect($validator->errors()->messages())->map(fn (array $messages): string => $messages[0])->all();

        $repoId = $item['selected_github_repo_id'] ?? null;
        $isKnown = $isOffered && Repository::query()->withoutVisibilityScope()->where(fn ($match) => $match->where('slug', $fullName)->orWhere('github_full_name', $fullName)->orWhere('github_repo_id', (int) $repoId))->exists();

        if ($fullName !== '' && ! isset($errors['selected_github_repo']) && $isKnown) {
            $errors['selected_github_repo'] = "{$fullName} is already on Yak.";
        }

        if (! $isOffered && ! isset($errors['selected_github_repo'])) {
            $errors['selected_github_repo'] = $user->isAdmin()
                ? "Yak cannot see {$fullName} with your GitHub account. Reload the page to ask GitHub again."
                : "Only somebody who administers {$fullName} on GitHub can add it. Reload the page to ask GitHub again.";
        }

        if (! $user->isAdmin() && ($item['sentry_projects'] ?? []) !== []) {
            $errors['sentry_projects'] = 'Only a Yak admin can link Sentry projects.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $batch
     */
    private function create(array $item, array $batch, User $user, RepositoryPermission $permission, DispatchRepositorySetupTask $dispatchSetup, bool $isCiBlank): string
    {
        $fullName = (string) $item['selected_github_repo'];
        $projects = array_values(array_unique(array_filter(array_map(fn (mixed $slug): string => trim((string) $slug), $item['sentry_projects'] ?? []), fn (string $slug): bool => $slug !== '')));
        $isReviewed = (bool) ($item['pr_review_enabled'] ?? false);

        $repository = Repository::create([
            'slug' => $fullName,
            'name' => $item['name'],
            'description' => filled($item['description'] ?? null) ? $item['description'] : null,
            'git_url' => "https://github.com/{$fullName}.git",
            'path' => '/home/yak/repos/' . str($fullName)->slug(),
            'default_branch' => $item['default_branch'],
            'ci_system' => $item['ci_system'],
            'sentry_projects' => $projects === [] ? null : $projects,
            'pr_review_enabled' => $isReviewed,
            'default_responsible_user_id' => $batch['default_responsible_user_id'] ?? null,
            'github_full_name' => $fullName,
            'github_repo_id' => $item['selected_github_repo_id'] ?? null,
            'github_installation_id' => $item['github_installation_id'] ?? null,
        ]);

        $this->people->rememberAdder($repository, $user, $permission);
        SyncRepositoryPeopleJob::dispatch($repository->id);
        $dispatchSetup($repository, $user);

        SyncSentryAlertsJob::dispatch($repository->id);

        if ($projects !== []) {
            SweepSentryBacklogJob::dispatch($repository->id);
        }

        FinishAddingRepositoryJob::dispatch($repository->id, $isCiBlank, $isReviewed && (bool) ($batch['apply_to_open_prs'] ?? false));

        return $repository->slug;
    }
}
