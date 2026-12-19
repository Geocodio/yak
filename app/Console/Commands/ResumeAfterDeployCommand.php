<?php

namespace App\Console\Commands;

use App\Jobs\Middleware\PausesDuringDrain;
use App\Services\DeployDrain;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('yak:resume')]
#[Description('Clear the drain flag so queue workers resume picking up agent jobs')]
class ResumeAfterDeployCommand extends Command
{
    /**
     * When the drain flag was last cleared. Ansible runs this command right after the container recreate, so a queue
     * reservation older than this belongs to a worker of the old container and will never be released.
     */
    public const RESUMED_AT_KEY = 'yak:resumed_at';

    public function handle(): int
    {
        Cache::forget(PausesDuringDrain::CACHE_KEY);
        Cache::forget(DeployDrain::STARTED_AT_KEY);
        Cache::forever(self::RESUMED_AT_KEY, now()->getTimestamp());

        $this->components->info('Drain flag cleared — workers will resume picking up tasks.');

        return self::SUCCESS;
    }
}
