<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Actions\DispatchRepositorySetupTask;
use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\BulkStoreRepositoriesRequest;
use App\Http\Requests\Repositories\RepositoryRules;
use App\Http\Resources\RepositorySetupProgressData;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Adds several GitHub repositories in one request and shows how their setup is going.
 */
class BulkRepositoryController extends Controller
{
    public function store(BulkStoreRepositoriesRequest $request, ApplyPrReviewToOpenPulls $applyPrReview, DispatchRepositorySetupTask $dispatchSetup, RepositoryVisibility $visibility, InstallationRepositories $installation): RedirectResponse
    {
        $batch = $request->validated();
        $errors = [];
        $created = [];

        // Sequential on purpose: a Sentry project that an earlier item just linked fails the later item that wants it too.
        foreach (array_values($batch['repositories']) as $index => $item) {
            // The page leaves the CI system blank while its detection is still running; detection then happens here.
            if (blank($item['ci_system'] ?? null)) {
                $item['ci_system'] = $installation->detectCiSystem((string) ($item['selected_github_repo'] ?? ''));
            }

            $itemErrors = $this->itemErrors($item);

            if ($itemErrors !== []) {
                foreach ($itemErrors as $field => $message) {
                    $errors["repositories.{$index}.{$field}"] = $message;
                }

                continue;
            }

            $created[] = $this->create($item, $batch, $request->user(), $applyPrReview, $dispatchSetup, $visibility);
        }

        if ($errors === []) {
            return redirect()->route('repos.adding', ['ids' => $created]);
        }

        return redirect()->route('repos.create')->withErrors($errors)->with('added', $created);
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
    private function itemErrors(array $item): array
    {
        $fullName = (string) ($item['selected_github_repo'] ?? '');

        $validator = Validator::make($item, [
            ...RepositoryRules::fields(null),
            'selected_github_repo' => ['required', ...RepositoryRules::fields(null)['selected_github_repo']],
            'pr_review_enabled' => ['boolean'],
        ]);

        $errors = collect($validator->errors()->messages())->map(fn (array $messages): string => $messages[0])->all();

        if ($fullName !== '' && ! isset($errors['selected_github_repo']) && Repository::query()->where('slug', $fullName)->orWhere('github_full_name', $fullName)->exists()) {
            $errors['selected_github_repo'] = "{$fullName} is already on Yak.";
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $batch
     */
    private function create(array $item, array $batch, ?User $user, ApplyPrReviewToOpenPulls $applyPrReview, DispatchRepositorySetupTask $dispatchSetup, RepositoryVisibility $visibility): string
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
        ]);

        // Once the repository exists, nothing below may fail the batch: the person sees it on the progress page.
        try {
            $visibility->ensureKnown($repository);
        } catch (\Throwable $e) {
            Log::warning('BulkRepositoryController: could not read the visibility of a new repository', ['repository' => $fullName, 'error' => $e->getMessage()]);
        }

        $dispatchSetup($repository, $user);

        SyncSentryAlertsJob::dispatch($repository->id);

        if ($projects !== []) {
            SweepSentryBacklogJob::dispatch($repository->id);
        }

        if ($isReviewed && ($batch['apply_to_open_prs'] ?? false)) {
            try {
                $applyPrReview($repository);
            } catch (\Throwable $e) {
                Log::warning('BulkRepositoryController: could not queue reviews for the open pull requests', ['repository' => $fullName, 'error' => $e->getMessage()]);
            }
        }

        return $repository->slug;
    }
}
