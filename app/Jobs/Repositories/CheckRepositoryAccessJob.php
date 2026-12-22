<?php

namespace App\Jobs\Repositories;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Reads again who can open every repository, for a person who misses one and just got access on GitHub.
 */
class CheckRepositoryAccessJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const string RUN_KIND = 'repository-access.check';

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $actionRunId)
    {
        $this->onQueue('default');
    }

    public function handle(RepositoryPeople $people): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        // The members of an internal repository are read once an hour, so the person who asks is looked up by name.
        try {
            if ($run->subject instanceof User) {
                $people->readFor($run->subject);
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        $readCount = 0;
        $repositories = Repository::selectable()->withoutVisibilityScope()->orderBy('id')->get();

        foreach ($repositories as $repository) {
            try {
                $people->sync($repository);
                $readCount++;
            } catch (Throwable $exception) {
                report($exception);
            }

            $run->heartbeat();
        }

        if ($readCount === 0 && $repositories->isNotEmpty()) {
            $run->fail('GitHub does not answer. Try again in a moment.');

            return;
        }

        Cache::forget(RepositoryPeople::FAILED_KEY);
        $run->succeed();
    }
}
