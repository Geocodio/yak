<?php

namespace App\Http\Resources;

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\User;

/**
 * Flattens a {@see Repository} into the plain array shape the repositories
 * index table renders. Business logic ported from the deleted RepoList
 * component.
 */
final class RepositorySummaryData
{
    /**
     * @return array{
     *     slug: string,
     *     name: string,
     *     access: 'admin'|'write'|'read',
     *     ciLabel: string,
     *     setupStatus: string,
     *     sandboxBaseVersion: ?int,
     *     currentBaseVersion: int,
     *     isActive: bool,
     *     isDefault: bool,
     *     isPublic: bool,
     *     isVisibilityUnknown: bool,
     *     tasksTotal: int,
     *     tasks7d: int,
     *     prReviewEnabled: bool,
     *     prReviews30d: int,
     *     needsDatasetApproval: bool,
     *     approvalLevel: int,
     *     approvalMode: 'off'|'shadow'|'enforce',
     * }
     */
    public static function from(Repository $repository, int $prReviews30d, RepositoryPermission $access, User $viewer): array
    {
        return [
            'slug' => $repository->slug,
            'name' => $repository->name,
            'access' => $access->value,
            'ciLabel' => self::ciSystemLabel($repository->ci_system),
            'setupStatus' => $repository->setup_status,
            'sandboxBaseVersion' => $repository->sandbox_base_version,
            'currentBaseVersion' => (int) config('yak.sandbox.base_version', 1),
            'isActive' => $repository->is_active,
            'isDefault' => $repository->is_default,
            'isPublic' => $repository->isPublicOnGitHub(),
            'isVisibilityUnknown' => $repository->isVisibilityUnknown(),
            'tasksTotal' => (int) $repository->tasks_count,
            'tasks7d' => (int) $repository->tasks_recent_count,
            'prReviewEnabled' => (bool) $repository->pr_review_enabled,
            'prReviews30d' => $prReviews30d,
            'needsDatasetApproval' => RepositoryDatasetData::needsApproval($repository, $viewer),
            'approvalLevel' => $repository->approvalLevel(),
            'approvalMode' => $repository->approvalMode(),
        ];
    }

    public static function ciSystemLabel(string $ciSystem): string
    {
        return match ($ciSystem) {
            'github_actions' => 'GitHub Actions',
            'drone' => 'Drone',
            default => ucfirst($ciSystem),
        };
    }
}
