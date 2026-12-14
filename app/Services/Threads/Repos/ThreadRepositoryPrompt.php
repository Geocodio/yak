<?php

namespace App\Services\Threads\Repos;

use App\Enums\RepositorySetupStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PublicRepos\RepositoryMix;
use Illuminate\Support\Collection;

/**
 * What the agent is told about the repositories of a multi-repo thread.
 */
class ThreadRepositoryPrompt
{
    /** Empty for a thread with a single repository that is not the workspace. */
    public static function section(Thread $thread): string
    {
        $repositories = self::repositories($thread);
        $sections = [];

        if ($thread->isWorkspaceOnly()) {
            $sections[] = trim(view('prompts.partials.workspace')->render());
        }

        // The workspace section describes the workspace, so only the repositories that joined it are listed.
        $listed = $repositories->reject(fn (ThreadRepository $repository): bool => $repository->repo === Repository::WORKSPACE_SLUG);

        if ($repositories->count() >= 2) {
            $sections[] = trim(view('prompts.partials.repositories', ['repositories' => $listed, 'publicRepositories' => $thread->hasPublicRepoLimits() ? [] : $listed->filter(fn (ThreadRepository $repository): bool => app(RepositoryMix::class)->isPublic($repository->repo))->pluck('repo')->all()])->render());
        }

        return implode("\n\n", $sections);
    }

    /**
     * @return list<string>
     */
    public static function extraDirectories(Thread $thread): array
    {
        return array_values(self::repositories($thread)
            ->filter(fn (ThreadRepository $repository): bool => $repository->isExtra())
            ->map(fn (ThreadRepository $repository): string => $repository->sandbox_path)
            ->all());
    }

    public static function setupFailureNotice(Thread $thread): ?string
    {
        $failed = self::repositories($thread)->first(fn (ThreadRepository $repository): bool => $repository->setup_status === RepositorySetupStatus::Failed);

        return $failed === null ? null : "Setup failed for {$failed->repo}. Stop and ask the person before continuing in that repo.";
    }

    /**
     * @return Collection<int, ThreadRepository>
     */
    private static function repositories(Thread $thread): Collection
    {
        return $thread->repositories()->orderByRaw("role = 'primary' desc")->orderBy('id')->get();
    }
}
