<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('yak:sync-repository-visibility {--unknown : Only ask about repositories whose visibility is not known yet}')]
#[Description('Store whether each active repository is public on GitHub')]
class SyncRepositoryVisibilityCommand extends Command
{
    public function handle(RepositoryVisibility $visibility): int
    {
        $query = Repository::selectable()->where('is_active', true);

        if ($this->option('unknown')) {
            $query->whereNull('github_visibility');
        }

        $isFullRun = ! $this->option('unknown');

        $query->each(function (Repository $repository) use ($visibility, $isFullRun): void {
            if ($visibility->refresh($repository) === null && $isFullRun) {
                Log::warning('Could not learn the GitHub visibility of a repository', ['repository_id' => $repository->id, 'repository_slug' => $repository->slug]);
            }
        });

        return self::SUCCESS;
    }
}
