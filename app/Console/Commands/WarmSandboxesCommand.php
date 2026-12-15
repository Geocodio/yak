<?php

namespace App\Console\Commands;

use App\Services\Threads\WarmSandboxes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:warm-sandboxes')]
#[Description('Delete sandboxes warmed while typing that nobody holds any more')]
class WarmSandboxesCommand extends Command
{
    public function handle(WarmSandboxes $warmSandboxes): int
    {
        $this->components->info('Deleted ' . $warmSandboxes->sweep() . ' warm sandbox(es)');

        return self::SUCCESS;
    }
}
