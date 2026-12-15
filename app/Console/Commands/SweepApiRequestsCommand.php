<?php

namespace App\Console\Commands;

use App\Services\Threads\Api\ApiRequests;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:sweep-api-requests')]
#[Description('End API requests whose worker died, resume the ones waiting for a preview, and start queued ones')]
class SweepApiRequestsCommand extends Command
{
    public function handle(ApiRequests $requests): int
    {
        $requests->sweep();

        return self::SUCCESS;
    }
}
