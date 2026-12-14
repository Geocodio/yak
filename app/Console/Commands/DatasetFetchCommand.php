<?php

namespace App\Console\Commands;

use App\Console\Concerns\ReadsTypedInput;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:dataset-fetch {repository : Repository slug or GitHub name, such as acme/app}')]
#[Description('Turn on updates for a repository dataset when needed, and start an update now')]
class DatasetFetchCommand extends Command
{
    use ReadsTypedInput;

    public function handle(DatasetUpdates $updates): int
    {
        $name = $this->stringArgument('repository');
        $repository = Repository::where('slug', $name)->orWhere('github_full_name', $name)->first();
        $dataset = $repository === null ? null : $updates->sync($repository);
        $config = $repository === null ? null : DatasetConfig::fromRepository($repository);

        if ($dataset === null || $config === null) {
            $this->error($repository === null ? 'Unknown repository.' : "{$name} declares no data.");

            return self::FAILURE;
        }

        if ($dataset->needsApproval($config)) {
            $updates->enable($dataset, null);
            $logins = $config->loginNames() === [] ? 'no logins' : 'the logins ' . implode(', ', $config->loginNames());
            $size = $config->sizeGb === null ? 'no size limit' : "{$config->sizeGb} GB";
            $this->info("Turned on for {$name} with {$logins} and {$size}.");
        } else {
            $updates->retryNow($dataset);
        }

        $this->info('An update is queued. Watch it in the repository settings.');

        return self::SUCCESS;
    }
}
