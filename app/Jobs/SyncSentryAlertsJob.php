<?php

namespace App\Jobs;

use App\Channels\Sentry\SentryAlertSync;
use App\Models\Repository;
use App\Models\SentryAlert;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Brings the Sentry alerts of one repository in line with its linked projects and policy. Every sync takes one lock,
 * so the step that deletes hand-made alerts never sees an alert that another sync has made but not yet saved.
 */
class SyncSentryAlertsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $repositoryId) {}

    /**
     * Every repository that has linked projects or alerts to remove.
     */
    public static function dispatchForAll(): void
    {
        // A web request calls this too, and the alerts are not limited to what that person can open.
        Repository::selectable()->withoutVisibilityScope()
            ->where(fn ($query) => $query->whereJsonLength('sentry_projects', '>', 0)->orWhereIn('id', SentryAlert::query()->select('repository_id')))
            ->pluck('id')
            ->each(fn (int $id) => self::dispatch($id));
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('sentry-alerts'))->releaseAfter(15)->expireAfter(180)];
    }

    /** A job released while it waits for the lock is not a failure; only thrown exceptions count against maxExceptions. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(SentryAlertSync $sync): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository !== null) {
            $sync->sync($repository);
        }
    }
}
