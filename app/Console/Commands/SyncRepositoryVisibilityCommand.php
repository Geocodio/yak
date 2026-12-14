<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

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

        $query->each(fn (Repository $repository) => $visibility->refresh($repository));

        return self::SUCCESS;
    }
}
