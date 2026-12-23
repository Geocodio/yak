<?php

namespace App\Jobs\Repositories;

use App\Models\Repository;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads from GitHub who can open one repository. A failure keeps the last read; the next run tries again.
 */
class SyncRepositoryPeopleJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $repositoryId)
    {
        $this->onQueue('default');
    }

    /** One job for each repository, switched-off ones included, because their threads stay readable. */
    public static function dispatchForAll(): void
    {
        Repository::selectable()->withoutVisibilityScope()->orderBy('id')->pluck('id')->each(fn (int $id) => self::dispatch($id));
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(RepositoryPeople $people): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        try {
            $people->sync($repository);
            Cache::forget(RepositoryPeople::FAILED_KEY);
        } catch (Throwable $exception) {
            Cache::put(RepositoryPeople::FAILED_KEY, true, now()->addMinutes(20));
            Log::warning('Could not read who can open a repository on GitHub', ['repository_id' => $repository->id, 'error' => $exception->getMessage()]);
        }
    }

    /** The queue stops a read that takes too long, and only this hears of it. */
    public function failed(?Throwable $exception): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository !== null) {
            app(RepositoryPeople::class)->rememberFailedRead($repository);
        }
    }
}
