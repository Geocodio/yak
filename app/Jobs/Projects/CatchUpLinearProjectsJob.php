<?php

namespace App\Jobs\Projects;

use App\Models\LinearOauthConnection;
use App\Services\Projects\LinearProjectFollower;
use App\Services\Projects\LinearProjects;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Finds what the events of Linear did not bring: tickets that moved and projects that ended while Linear or Yak was
 * away.
 */
class CatchUpLinearProjectsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(LinearProjectFollower $follower): void
    {
        if (LinearOauthConnection::active() === null) {
            LinearProjects::recordAnswer();

            return;
        }

        try {
            $follower->catchUp();
            LinearProjects::recordAnswer();
        } catch (RuntimeException $exception) {
            LinearProjects::recordFailure();
            report($exception);
        }
    }
}
