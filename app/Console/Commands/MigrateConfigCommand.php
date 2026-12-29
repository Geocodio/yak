<?php

namespace App\Console\Commands;

use App\Actions\OpenConfigMigrationPullRequest;
use App\Console\Concerns\ReadsTypedInput;
use App\Models\Repository;
use App\Services\RepositoryConfig;
use App\Services\YakConfigFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:migrate-config {--repo= : Only migrate this repository slug} {--dry-run : List the files without opening pull requests}')]
#[Description('Open a pull request per active repository that moves its stored settings into .yak/')]
class MigrateConfigCommand extends Command
{
    use ReadsTypedInput;

    public function handle(OpenConfigMigrationPullRequest $migrate, YakConfigFiles $configFiles, RepositoryConfig $config): int
    {
        $slug = $this->stringOption('repo');

        $repositories = Repository::selectable()
            ->where('is_active', true)
            ->when(filled($slug), fn ($query) => $query->where('slug', $slug))
            ->get();

        $failed = false;

        foreach ($repositories as $repository) {
            $snapshot = $config->snapshot($repository);

            if (! $snapshot->canMigrateSettings()) {
                $this->components->warn("{$repository->slug} already has .yak/ files");

                continue;
            }

            try {
                if ($this->option('dry-run')) {
                    $this->components->info($repository->slug . ': ' . implode(', ', array_keys($configFiles->forMigration($repository, $snapshot)['files'])));

                    continue;
                }

                $pullRequest = $migrate->handle($repository);
                $this->components->info("{$repository->slug}: {$pullRequest['url']}" . ($pullRequest['created'] ? '' : ' (already open)'));
            } catch (\Throwable $exception) {
                $failed = true;
                $this->components->error("{$repository->slug}: {$exception->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
