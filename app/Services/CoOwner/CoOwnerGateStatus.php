<?php

namespace App\Services\CoOwner;

use App\Models\Repository;
use App\Services\RepositoryConfig;
use Illuminate\Support\Facades\Cache;

/**
 * The read-only co-owner gate status shown on the repository page: the mode
 * from `.yak/config.yml`, the concerns file in use, and whether the fallback
 * owner resolves to a linked user with write access. Cached per repository and default-branch commit for 10 minutes.
 */
class CoOwnerGateStatus
{
    private const CACHE_MINUTES = 10;

    public function __construct(
        private GitHubWriteAccess $writeAccess,
        private RepositoryConfig $config,
    ) {}

    /**
     * @return array{mode: string, source: string, profile: ?array{path: string, concernCount: int}, fallbackOwner: ?array{name: string, resolves: bool}}
     */
    public function for(Repository $repository): array
    {
        $snapshot = $this->config->snapshot($repository);
        $sha = $snapshot->commitSha;

        $status = $sha === null
            ? $this->compute($repository)
            : Cache::remember(
                "co-owner:gate-status:{$repository->id}:{$sha}",
                now()->addMinutes(self::CACHE_MINUTES),
                fn (): array => $this->compute($repository),
            );

        $status['fallbackOwner'] = $this->fallbackOwner($repository);

        return $status;
    }

    /** @return ?array{name: string, resolves: bool} */
    public function fallbackOwner(Repository $repository): ?array
    {
        $user = $repository->defaultResponsibleUser;

        return $user === null ? null : [
            'name' => $user->name,
            'resolves' => $this->writeAccess->hasWriteAccess($repository, $user),
        ];
    }

    /**
     * @return array{mode: string, source: string, profile: ?array{path: string, concernCount: int}, fallbackOwner: ?array{name: string, resolves: bool}}
     */
    private function compute(Repository $repository): array
    {
        $settings = $repository->settings();
        $concerns = $settings->concerns();

        return [
            'mode' => $settings->coOwnerGateMode(),
            'source' => $concerns === null ? 'none' : 'file',
            'profile' => $concerns === null ? null : [
                'path' => '.yak/risk-profile.yml',
                'concernCount' => count($concerns),
            ],
            'fallbackOwner' => null,
        ];
    }
}
