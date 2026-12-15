<?php

namespace App\Jobs;

use App\Channels\Sentry\SentryBacklogSweep;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Reads the unresolved issues of the linked Sentry projects and starts threads for them, up to the daily limit.
 * It sweeps one repository, or every repository with linked projects when it has none.
 */
class SweepSentryBacklogJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public readonly ?int $repositoryId = null) {}

    public function uniqueId(): string
    {
        return (string) ($this->repositoryId ?? 'all');
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('sentry-backlog'))->releaseAfter(30)->expireAfter(900)];
    }

    /** A job released while it waits for the lock is not a failure; only thrown exceptions count against maxExceptions. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(SentryBacklogSweep $sweep): void
    {
        Repository::query()->selectable()->where('is_active', true)
            ->when($this->repositoryId !== null, fn ($query) => $query->whereKey($this->repositoryId))
            ->whereJsonLength('sentry_projects', '>', 0)
            ->each(fn (Repository $repository) => $sweep->sweep($repository));
    }
}
