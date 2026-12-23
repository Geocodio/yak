<?php

namespace App\Console\Commands;

use App\Console\Concerns\ReadsTypedInput;
use App\Http\Resources\RepositorySettingsData;
use App\Models\Repository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For a repository that is gone from GitHub or from the GitHub App: nobody can open it any more, so nobody can remove it
 * on its page either.
 */
#[Signature('yak:remove-repository {slug}')]
#[Description('Delete a repository that nobody can open any more, or switch it off when it has tasks')]
class RemoveRepositoryCommand extends Command
{
    use ReadsTypedInput;

    public function handle(): int
    {
        $repository = Repository::findBySlugOrAlias($this->stringArgument('slug'));

        if ($repository === null || $repository->is_workspace) {
            $this->components->error('Yak has no repository with that slug.');

            return self::FAILURE;
        }

        if (RepositorySettingsData::canDelete($repository)) {
            $repository->delete();
            $this->components->info("{$repository->slug} is deleted.");

            return self::SUCCESS;
        }

        $repository->update(['is_active' => false]);
        $this->components->info("{$repository->slug} has tasks, so it is switched off and not deleted.");

        return self::SUCCESS;
    }
}
