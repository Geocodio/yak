<?php

namespace App\Actions\Repositories;

use App\Enums\AutomationDraftState;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\Repository;
use App\Models\RepositorySlugAlias;
use App\Models\ThreadListView;
use App\Models\User;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RenameRepositorySlug
{
    /**
     * Every table whose `repo` column stores a repository slug. A test fails
     * when a table with a `repo` column is missing here.
     *
     * @var list<string>
     */
    public const REPO_TABLES = [
        'armed_merges',
        'tasks',
        'threads',
        'thread_repositories',
        'thread_diff_repositories',
        'thread_plan_parts',
        'pr_reviews',
        'pr_review_findings',
        'pr_review_skips',
        'pr_teammate_comments',
        'pr_teammate_reviews',
        'pr_teammate_review_threads',
        'pull_requests',
        'review_address_items',
        'review_address_rounds',
        'user_repository_settings',
        'claude_account_routes',
        'task_runs',
        'telemetry_events',
        'observations',
        'flaky_test_claims',
        'ci_job_failures',
        'ci_failure_claims',
        'ci_default_branch_greens',
    ];

    /** Automation tables that key their rows by the slug in a `repository` column. */
    private const array AUTOMATION_REPOSITORY_TABLES = ['automation_runs', 'automation_memory_versions', 'automation_events', 'automation_follow_ups', 'automation_readings'];

    /**
     * Automations keep the slug in columns and inside JSON (the list, notes and limits per repository), so their memory
     * and limits follow the repository to its new name.
     */
    private function renameInAutomations(string $oldSlug, string $newSlug): void
    {
        foreach (self::AUTOMATION_REPOSITORY_TABLES as $table) {
            DB::table($table)->where('repository', $oldSlug)->update(['repository' => $newSlug]);
        }

        $rename = fn (array $keyed): array => array_combine(array_map(fn ($key) => $key === $oldSlug ? $newSlug : $key, array_keys($keyed)), array_values($keyed));

        // A waiting draft keeps the repository it starts its thread in inside its payload.
        foreach (AutomationDraft::query()->where('state', AutomationDraftState::Waiting)->lazyById() as $draft) {
            if (($draft->payload['repo'] ?? null) === $oldSlug) {
                $draft->forceFill(['payload' => ['repo' => $newSlug] + $draft->payload])->saveQuietly();
            }
        }

        $versions = app(AutomationVersions::class);

        foreach (Automation::query()->where('repository', $oldSlug)->get() as $automation) {
            $automation->forceFill(['repository' => $newSlug])->saveQuietly();
            $versions->renameRepository($automation, $oldSlug, $newSlug);
        }

        // JSON escapes the slash of a slug, so the rows are matched here rather than with LIKE; a team has few automations.
        foreach (Automation::query()->whereNotNull('repositories')->orWhereNotNull('repository_notes')->orWhereNotNull('guardrails')->lazyById() as $automation) {
            if (! in_array($oldSlug, $automation->repositories ?? [], true) && ! array_key_exists($oldSlug, $automation->repository_notes ?? []) && ! array_key_exists($oldSlug, (array) (($automation->guardrails ?? [])[Guardrails::REPOSITORIES] ?? []))) {
                continue;
            }

            $guardrails = $automation->guardrails ?? [];

            if (is_array($guardrails[Guardrails::REPOSITORIES] ?? null)) {
                $guardrails[Guardrails::REPOSITORIES] = $rename($guardrails[Guardrails::REPOSITORIES]);
            }

            $automation->forceFill([
                'repositories' => $automation->repositories === null ? null : array_map(fn (string $slug): string => $slug === $oldSlug ? $newSlug : $slug, $automation->repositories),
                'repository_notes' => $automation->repository_notes === null ? null : $rename($automation->repository_notes),
                'guardrails' => $guardrails,
            ])->saveQuietly();
            $versions->renameRepository($automation, $oldSlug, $newSlug);
        }
    }

    /** A project file and each of its versions list the repositories that say who may open it. JSON escapes the slash of a slug, so the rows are matched here. */
    private function renameInProjectFiles(string $oldSlug, string $newSlug): void
    {
        foreach (['project_files', 'project_file_versions'] as $table) {
            foreach (DB::table($table)->select(['id', 'repositories'])->lazyById() as $row) {
                $slugs = (array) json_decode($row->repositories, true);

                if (in_array($oldSlug, $slugs, true)) {
                    DB::table($table)->where('id', $row->id)->update(['repositories' => json_encode(array_map(fn (string $slug): string => $slug === $oldSlug ? $newSlug : $slug, $slugs))]);
                }
            }
        }
    }

    /** A saved view of the Reviews list keeps the slug in its repository filter. */
    private function renameInReviewViews(string $oldSlug, string $newSlug): void
    {
        foreach (User::query()->whereNotNull('review_list_views')->lazyById() as $user) {
            $views = array_map(function (array $view) use ($oldSlug, $newSlug): array {
                if (isset($view['filters']['repo'])) {
                    $view['filters']['repo'] = array_map(fn (string $slug): string => $slug === $oldSlug ? $newSlug : $slug, $view['filters']['repo']);
                }

                return $view;
            }, $user->review_list_views ?? []);

            $user->forceFill(['review_list_views' => $views])->saveQuietly();
        }
    }

    /** Work asked for on a GitHub issue keeps the slug in its external id (`acme/app#12`), also after it moved to another repository. */
    private function renameInIssueTasks(string $oldSlug, string $newSlug): void
    {
        $prefix = "{$oldSlug}#";

        foreach (DB::table('tasks')->where('external_id', 'like', "{$prefix}%")->pluck('external_id', 'id') as $id => $externalId) {
            if (str_starts_with($externalId, $prefix)) {
                DB::table('tasks')->where('id', $id)->update(['external_id' => $newSlug . substr($externalId, strlen($oldSlug))]);
            }
        }
    }

    /**
     * Rename the repository's slug everywhere it is stored and keep the old
     * slug as an alias. Returns false, changing nothing, when the new slug is
     * the current one or belongs to another repository.
     */
    public function handle(Repository $repository, string $newSlug): bool
    {
        $renamed = DB::transaction(function () use ($repository, $newSlug): bool {
            $locked = Repository::query()->lockForUpdate()->findOrFail($repository->id);
            $oldSlug = $locked->slug;

            if ($oldSlug === $newSlug) {
                return false;
            }

            $takenByOther = Repository::query()->where('slug', $newSlug)->where('id', '!=', $locked->id)->exists()
                || RepositorySlugAlias::query()->where('slug', $newSlug)->where('repository_id', '!=', $locked->id)->exists();

            if ($takenByOther) {
                return false;
            }

            RepositorySlugAlias::query()->where('repository_id', $locked->id)->where('slug', $newSlug)->delete();
            RepositorySlugAlias::query()->firstOrCreate(['slug' => $oldSlug], ['repository_id' => $locked->id]);

            foreach (self::REPO_TABLES as $table) {
                DB::table($table)->where('repo', $oldSlug)->update(['repo' => $newSlug]);
            }

            $this->renameInIssueTasks($oldSlug, $newSlug);
            DB::table('review_tuning_suggestions')->where('scope', $oldSlug)->update(['scope' => $newSlug]);
            $this->renameInAutomations($oldSlug, $newSlug);
            ThreadListView::renameRepo($oldSlug, $newSlug);
            $this->renameInProjectFiles($oldSlug, $newSlug);
            $this->renameInReviewViews($oldSlug, $newSlug);

            $locked->update(['slug' => $newSlug]);

            return true;
        });

        if ($renamed) {
            $repository->refresh();
        } else {
            Log::warning('Repository slug rename skipped', [
                'repository_id' => $repository->id,
                'slug' => $repository->slug,
                'requested' => $newSlug,
            ]);
        }

        return $renamed;
    }
}
