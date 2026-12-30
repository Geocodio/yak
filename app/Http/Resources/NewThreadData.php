<?php

namespace App\Http\Resources;

use App\Enums\ThreadVisibility;
use App\Models\Repository;
use App\Models\User;
use App\Services\Threads\Repos\RepositorySetupProgress;

/**
 * What the new-thread form needs: the active repositories, the account picker
 * and the repository to preselect. Shared by the `Threads/New` page and the
 * new-thread dialog in the app shell.
 */
final class NewThreadData
{
    /**
     * @return array{
     *     repos: list<array{slug: string, fullName: string, name: string, setupStatus: 'pending'|'running'|'ready'|'failed', setupStep: ?string, setupFailure: ?string, isPublic: bool, isVisibilityUnknown: bool}>,
     *     picker: array<string, mixed>,
     *     defaultRepo: ?string,
     *     defaultVisibility: 'team'|'private',
     *     lastPicks: array{repo: string, repositories: list<array{repo: string, role: string}>}|null,
     * }
     */
    public static function for(?User $user): array
    {
        $repositories = Repository::selectable()->where('is_active', true)->orderByDesc('is_default')->orderBy('slug')->get();

        $defaultRepo = $repositories->firstWhere('is_default', true) ?? ($repositories->count() === 1 ? $repositories->first() : null);

        $repos = [];

        foreach ($repositories as $repository) {
            $progress = RepositorySetupProgress::for($repository);
            $repos[] = ['slug' => $repository->slug, 'fullName' => $repository->github_full_name ?: $repository->slug, 'name' => $repository->name, 'setupStatus' => $progress['status'], 'setupStep' => $progress['step'], 'setupFailure' => $progress['failure'], 'isPublic' => $repository->isPublicOnGitHub(), 'isVisibilityUnknown' => $repository->isVisibilityUnknown()];
        }

        $lastPicks = $user?->last_thread_picks;

        return [
            'repos' => $repos,
            'picker' => AccountPickerData::forUser($user),
            'defaultRepo' => $defaultRepo?->slug,
            'defaultVisibility' => ($user->default_thread_visibility ?? ThreadVisibility::Team)->value,
            // Releases before this one stored the account too; the routing of the repository picks it for each thread.
            'lastPicks' => $lastPicks === null ? null : ['repo' => $lastPicks['repo'], 'repositories' => $lastPicks['repositories']],
        ];
    }
}
