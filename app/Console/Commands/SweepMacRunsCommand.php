<?php

namespace App\Console\Commands;

use App\Services\Macs\MacLine;
use Illuminate\Console\Command;

class SweepMacRunsCommand extends Command
{
    protected $signature = 'yak:mac-runs';

    protected $description = 'Ends the Mac runs that no Mac works on, that ran too long or that nobody waits for';

    public function handle(MacLine $line): int
    {
        $line->sweep();

        return self::SUCCESS;
    }
}
