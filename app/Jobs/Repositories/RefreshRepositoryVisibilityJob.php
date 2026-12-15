<?php

namespace App\Jobs\Repositories;

use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Learns whether the repository is public on GitHub and tells the open settings pages. The header shows
 * "unknown" until it finishes.
 */
class RefreshRepositoryVisibilityJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $repositoryId)
    {
        $this->onQueue('default');
    }

    public function handle(RepositoryVisibility $visibility): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        $visibility->ensureKnown($repository);
        RemoteAudience::forRepository($repository, ['header'])->notify();
    }
}
